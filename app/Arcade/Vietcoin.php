<?php

namespace App\Arcade;

use App\Chess\ChessMatch;
use App\Lieng\Hand;
use App\Lieng\Loans;
use App\Models\ChessRoom;
use App\Models\LiengWager;
use App\Models\User;
use App\Models\VietcoinAccount;
use App\Models\VietcoinEntry;
use App\Models\VietcoinTransfer;
use App\Models\VietcoinWager;
use App\Phom\Hand as PhomHand;
use App\Phom\Settlement;
use App\Poker\Hand as PokerHand;
use App\Pool\PoolMatch;
use App\Xiangqi\XiangqiMatch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * @phpstan-type GuestReward array{id: string, game: 'chess'|'pool'|'xiangqi'|'lieng'|'phom'|'poker', amount: int}
 * @phpstan-type WagerView array{stake: int, status: string, payout: int}
 *
 * @phpstan-import-type Party from VietcoinStatement
 */
final class Vietcoin
{
    public const LEGACY_OPENING_BALANCE = 10_000;

    public const OPENING_BALANCE = 10_000_000;

    public const ADMIN_OPENING_BALANCE = 10_000_000_000;

    public const GUEST_REWARD = 500;

    public const MAX_BALANCE = 9_007_199_254_740_991;

    public const SOLO_PRESENCE_SECONDS = 90;

    public const MAX_STAKE = 4_294_967_295;

    /** @return list<string> */
    public static function stakeRules(): array
    {
        return ['sometimes', 'integer:strict', 'min:0', 'max:'.self::MAX_STAKE];
    }

    public static function confirmSolo(Request $request, string $game, string $id): void
    {
        if ($request->session()->get($game.'.paid') === $id && ! self::renewSolo((int) $request->user()?->id, $game, $id)) {
            throw ValidationException::withMessages(['stake' => 'Phiên cược đã kết thúc. Hãy mở ván mới.']);
        }
        if ($request->session()->get($game.'.preview') === $id) {
            throw ValidationException::withMessages(['stake' => 'Hãy xác nhận thiết lập và mức cược trước khi chơi.']);
        }
    }

    public static function renewSolo(int $userId, string $game, string $id): bool
    {
        $cards = in_array($game, ['lieng', 'phom', 'poker'], true);
        $query = $cards
            ? LiengWager::query()->where('match_id', $id)->where('user_id', $userId)->where('bot_count', 0)
            : VietcoinWager::query()->whereKey($id)->where('first_user_id', $userId);

        return $query->where('game', $game)->whereNull('room_id')->where('status', 'held')
            ->where('expires_at', '>', now())->update(['expires_at' => now()->addSeconds(self::SOLO_PRESENCE_SECONDS)]) === 1;
    }

    // Pre-heartbeat solo games used a fixed 24-hour expiry. Only shorten
    // abandoned leases when no recent session for the player still has that match.
    public function retireInactiveSolo(): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }
        $cutoff = now()->subMinutes(5);
        $grace = now()->addSeconds(self::SOLO_PRESENCE_SECONDS);
        foreach (['vietcoin_wagers' => 'first_user_id', 'lieng_wagers' => 'user_id'] as $table => $owner) {
            $match = $table === 'lieng_wagers' ? 'match_id' : 'id';
            $changed = DB::table($table)->where('status', 'held')->whereNull('room_id')
                ->where('expires_at', '>', $grace)->where('expires_at', '<=', $cutoff->copy()->addDay())
                ->when($table === 'lieng_wagers', fn ($q) => $q->where('bot_count', 0))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('sessions')
                    ->whereColumn('sessions.user_id', "{$table}.{$owner}")->where('last_activity', '>=', $cutoff->getTimestamp())
                    // Laravel stores database session payloads in base64. With
                    // encrypted sessions, conservatively preserve any active login.
                    ->when(! config('session.encrypt'), fn ($session) => $session->whereRaw(
                        "position(convert_to({$table}.{$match}::text, 'UTF8') in decode(sessions.payload, 'base64')) > 0"
                    )))
                ->update(['expires_at' => $grace]);
            if ($changed > 0) {
                DB::statement("NOTIFY gameviet_admin, 'refresh'");
            }
        }
    }

    public function checkBalance(?User $user, int $stake): void
    {
        if ($stake > 0 && $stake > ($this->balance($user) ?? 0)) {
            throw ValidationException::withMessages(['stake' => 'Số dư Vietcoin không đủ mức cược này.']);
        }
    }

    public function startSolo(Request $request, string $game, string $id, ?string $previous, string $mode, int $stake, ?string $botId = null): void
    {
        $user = $request->user();
        if ($stake > 0 && ($user === null || $mode !== 'computer')) {
            throw ValidationException::withMessages(['stake' => 'Hãy đăng nhập và chọn đấu máy để đặt Vietcoin.']);
        }
        // A board shown in setup cannot have a wager or require settlement.
        if ($request->session()->get($game.'.preview') === $previous) {
            $previous = null;
        }
        if ($user === null || ($previous === null && $stake === 0)) {
            return;
        }

        DB::transaction(function () use ($user, $game, $id, $previous, $stake, $botId) {
            if ($previous !== null) {
                $held = $this->locked($previous);
                if ($held !== null && $held->expires_at !== null && $held->first_user_id === $user->id) {
                    $this->resolve($held, null, refund: false);
                }
            }
            if ($previous !== null) {
                VietcoinAccountant::collectBots($previous, $stake > 0 ? [GameBots::opponent($game, $id, $botId)['id']] : [], $stake);
            }
            if ($stake > 0) {
                $this->hold($id, $game, $stake, $user->id, null, previous: $previous, botId: $botId);
            }
        }, 3);
        if ($stake > 0) {
            $request->session()->put($game.'.paid', $id);
        } else {
            $request->session()->forget($game.'.paid');
        }
    }

    /** @param array{id: string, mode: string, status: string, winner: ?string, playerColor: string} $snapshot */
    public function finishSolo(Request $request, string $game, array $snapshot): void
    {
        if ($snapshot['mode'] !== 'computer' || $snapshot['status'] === 'playing') {
            return;
        }
        $won = $snapshot['winner'] === $snapshot['playerColor'];
        $user = $request->user();
        if ($user === null) {
            if ($won) {
                $request->session()->put('vietcoin.guestReward', [
                    'id' => $snapshot['id'], 'game' => $game, 'amount' => self::GUEST_REWARD,
                ]);
            }

            return;
        }

        DB::transaction(function () use ($user, $won, $snapshot) {
            $held = $this->locked($snapshot['id']);
            if ($held !== null && $held->expires_at !== null && $held->first_user_id === $user->id) {
                $this->resolve($held, $won ? $user->id : null, refund: $snapshot['winner'] === null);
            }
        }, 3);
    }

    public function startRoom(ChessRoom $room, string $matchId): void
    {
        if ($room->vietcoin_stake === 0 || $room->black_player === null) {
            return;
        }
        $this->hold($matchId, $room->game_type, $room->vietcoin_stake,
            (int) substr($room->white_player, 5), (int) substr($room->black_player, 5), (int) $room->getKey());
    }

    public function finishRoom(ChessRoom $room, ChessMatch|PoolMatch|XiangqiMatch $match): void
    {
        if ($room->vietcoin_stake === 0 || $match->statusAtCurrentPosition() === 'playing') {
            return;
        }
        $held = $this->locked($match->id);
        if ($held === null) {
            return;
        }
        $winner = $match->snapshot()['winner'];
        $this->resolve($held, match ($winner) {
            'w' => $held->first_user_id,
            'b' => $held->second_user_id,
            default => null,
        }, refund: $winner === null || $held->first_user_id === null || $held->second_user_id === null);
    }

    public function refundRoom(ChessRoom $room): void
    {
        if ($room->vietcoin_stake > 0 && ($held = $this->locked($room->match['id'])) !== null) {
            $this->resolve($held, null, refund: true);
        }
    }

    // Idempotent, bound to both the authenticated player and the exact match.
    public function exitSolo(int $userId, string $match): void
    {
        DB::transaction(function () use ($userId, $match) {
            $duel = VietcoinWager::query()->whereNotNull('expires_at')->where('first_user_id', $userId)->lockForUpdate()->find($match);
            if ($duel !== null) {
                if ($duel->status === 'held') {
                    $this->resolve($duel, null, false);
                }
            } else {
                $wager = LiengWager::query()->where('match_id', $match)->where('user_id', $userId)->whereNotNull('expires_at')
                    ->where('bot_count', 0)->lockForUpdate()->first();
                if ($wager === null) {
                    return;
                }
                if ($wager->status === 'held' && $wager->solo_hand !== null) {
                    $this->closeSoloLieng(Hand::restore($wager->solo_hand));
                }
            }
            VietcoinAccountant::collectBots($match);
        }, 3);
    }

    public function reconcile(): void
    {
        VietcoinWager::query()->where('status', 'held')
            ->where(fn ($wagers) => $wagers
                ->where('expires_at', '<=', now())
                ->orWhere(fn ($room) => $room->whereNull('expires_at')->whereNull('room_id')))
            ->chunkById(50, function (Collection $wagers) {
                foreach ($wagers as $wager) {
                    DB::transaction(function () use ($wager) {
                        $held = $this->locked($wager->id);
                        // A presence renewal may have committed after the scan.
                        if ($held !== null && ($held->expires_at === null ? $held->room_id === null : $held->expires_at->lte(now()))) {
                            $this->resolve($held, null, refund: $held->expires_at === null);
                            if ($held->bot_funded) {
                                VietcoinAccountant::collectBots($held->id);
                            }
                        }
                    }, 3);
                }
            });
    }

    /** @return GuestReward|null */
    public function guestReward(Request $request): ?array
    {
        /** @var GuestReward|null $reward */
        $reward = $request->session()->get('vietcoin.guestReward');

        return $reward;
    }

    public function claimGuest(Request $request, User $user): bool
    {
        $reward = $this->guestReward($request);
        if ($reward === null) {
            return false;
        }
        $claimed = DB::transaction(function () use ($reward, $user) {
            if ($user->is_admin) {
                return false;
            }
            $adminId = $this->activeAdminId();
            if ($adminId === null) {
                throw ValidationException::withMessages(['reward' => 'Quỹ thưởng chưa sẵn sàng. Hãy nhận lại sau.']);
            }
            $wallets = $this->wallets([$user->id, $adminId]);
            $wallet = $wallets->findOrFail($user->id);
            $admin = $wallets->findOrFail($adminId);
            $id = $reward['id'];
            if (VietcoinEntry::query()->where('user_id', $wallet->id)->where('kind', 'guest_win')
                ->orWhere('event_key', 'guest:'.$id)->exists()) {
                return false;
            }

            if ($this->available($admin, lockDebt: true) < self::GUEST_REWARD) {
                throw ValidationException::withMessages(['reward' => 'Quỹ thưởng đang thiếu Vietcoin. Hãy nhận lại sau.']);
            }

            VietcoinAccountant::post($wallet, 'guest:'.$id, 'guest_win', $reward['game'], self::GUEST_REWARD,
                counterparty: VietcoinStatement::party('Quỹ thưởng Game Việt', $adminId, VietcoinAccount::numberFor($adminId)));
            VietcoinAccountant::post($admin, 'guest:'.$id.':out', 'guest_reward', $reward['game'], -self::GUEST_REWARD,
                counterparty: VietcoinStatement::party($wallet->name, $wallet->id, VietcoinAccount::numberFor($wallet->id)));

            return true;
        }, 3);
        $request->session()->forget('vietcoin.guestReward');

        return $claimed;
    }

    /** @return WagerView|null */
    public function details(string $id, ?User $user): ?array
    {
        if ($user === null) {
            return null;
        }
        $wager = VietcoinWager::query()->find($id);
        if ($wager === null || ! in_array($user->id, [$wager->first_user_id, $wager->second_user_id], true)) {
            return null;
        }

        return [
            'stake' => $wager->amount,
            'status' => $wager->status,
            'payout' => $wager->status === 'refunded' ? $wager->amount : ($wager->winner_id === $user->id ? 2 * $wager->amount : 0),
        ];
    }

    /** @return array{wager: WagerView|null, walletBalance: int|null, guestReward: int|null} */
    public function playProps(Request $request, ?string $matchId): array
    {
        $user = $request->user();
        $guestReward = $user === null ? $this->guestReward($request) : null;

        return [
            'wager' => $matchId === null ? null : $this->details($matchId, $user),
            'walletBalance' => $this->balance($user),
            'guestReward' => $guestReward !== null && $guestReward['id'] === $matchId ? $guestReward['amount'] : null,
        ];
    }

    public function balance(?User $user): ?int
    {
        $wallet = $user === null ? null : User::query()->find($user->id);

        return $wallet === null ? null : $this->available($wallet);
    }

    public function available(User $wallet, bool $lockDebt = false): int
    {
        return $wallet->vietcoin_balance - Loans::reservedForRepayment($wallet, $lockDebt);
    }

    /** @param list<int> $ids */
    public function holdLieng(Hand|PhomHand|PokerHand $hand, array $ids, ?int $room = null, ?string $previous = null): bool
    {
        $state = $hand->store();
        $id = $state['id'];
        $amount = $state['stake'];
        $deposits = [];
        foreach ($state['seats'] as $seat) {
            if ($seat['id'] !== null) {
                $deposits[$seat['id']] = $hand instanceof PhomHand ? 0 : $seat['paid'];
            }
        }
        $game = $state['game'] ?? 'lieng';
        $botSeats = array_filter($state['seats'], fn (array $seat): bool => $seat['bot']);
        $bots = array_column($botSeats, 'botId');
        if ($previous !== null) {
            VietcoinAccountant::collectBots($previous, $amount > 0 ? $bots : [], $amount);
        }
        if ($amount === 0) {
            return true;
        }
        if (count($bots) !== count($botSeats)) {
            throw new LogicException('Missing bot identity.');
        }
        $reserve = $hand->botReserve();
        $adminId = $reserve > 0 ? VietcoinAccountant::sponsor($ids) : null;
        $wallets = $this->wallets($adminId === null ? $ids : [...$ids, $adminId]);
        if ($wallets->count() !== count($ids) + (int) ($adminId !== null)) {
            return false;
        }
        $allIn = [];
        foreach ($ids as $player) {
            $wallet = $wallets->findOrFail($player);
            $available = $this->available($wallet, lockDebt: true);
            if ($available < $amount) {
                return false;
            }
            if ($available === $deposits[$player]) {
                $allIn[] = $wallet->id;
            }
        }
        $stacks = [];
        if ($adminId !== null) {
            $stacks = VietcoinAccountant::allocate($wallets->findOrFail($adminId), $game, $id, $bots,
                $amount,
                $room === null ? $ids[0] : null, $room, $previous);
        }
        if ($hand instanceof Hand || $hand instanceof PokerHand) {
            $hand->startWalletTurns($allIn, $stacks);
        }
        foreach ($ids as $player) {
            $wallet = $wallets->findOrFail($player);
            $deposit = $deposits[$player];
            LiengWager::query()->create([
                'game' => $game, 'bot_funded' => $adminId !== null,
                'match_id' => $id, 'user_id' => $wallet->id, 'room_id' => $room,
                'reserved' => $deposit, 'expires_at' => $room === null ? now()->addSeconds(self::SOLO_PRESENCE_SECONDS) : null,
                'solo_hand' => $room === null ? $hand->store() : null,
            ]);
            if ($deposit > 0) {
                VietcoinAccountant::post($wallet, "hold:{$id}:{$wallet->id}", 'hold', $game, -$deposit);
            }
        }

        return true;
    }

    // The caller serializes the hand and settles it in the same transaction.
    public function playLieng(Hand|PhomHand|PokerHand $hand, int $seat, string $action, ?int $amount): void
    {
        if ($hand instanceof PhomHand || ! $hand->usesWallet() || $action === 'fold' || $action === 'check') {
            $hand->play($seat, $action, $amount);

            return;
        }
        $state = $hand->store();
        $player = $state['seats'][$seat];
        $id = $state['id'];
        $wager = LiengWager::query()->where('match_id', $id)->where('status', 'held')
            ->where('user_id', $player['id'])->lockForUpdate()->first();
        $wallets = $this->wallets($this->liveLiengPlayers($hand));
        $wallet = $wallets->find($player['id']);
        if ($wager === null || $wallet === null || ($wager->expires_at !== null && $wager->expires_at->lte(now()))) {
            throw ValidationException::withMessages(['stake' => 'Khoản cược của ván này đã hết hiệu lực.']);
        }
        $hand->play($seat, $action, $amount, $wallets->mapWithKeys(
            fn (User $member): array => [$member->id => $this->available($member, lockDebt: true)],
        )->all());
        $paid = $hand->store()['seats'][$seat]['paid'];
        $delta = $paid - $player['paid'];
        if ($delta > 0) {
            VietcoinAccountant::post($wallet, "hold:{$id}:{$wallet->id}:{$state['version']}", 'hold', $state['game'] ?? 'lieng', -$delta);
            $wager->update(['reserved' => $wager->reserved + $delta]);
        }
    }

    /** @return list<int> */
    private function liveLiengPlayers(Hand|PokerHand $hand): array
    {
        $ids = [];
        foreach ($hand->store()['seats'] as $seat) {
            if ($seat['id'] !== null && ! $seat['folded'] && ! ($seat['allIn'] ?? false)) {
                $ids[] = $seat['id'];
            }
        }

        return $ids;
    }

    /** @return array<int, int> */
    public function liengBalances(Hand|PhomHand|PokerHand $hand, bool $lock = false): array
    {
        if ($hand instanceof PhomHand || ! $hand->usesWallet() || $hand->nextAt() !== null) {
            return [];
        }
        $ids = $this->liveLiengPlayers($hand);
        $wallets = $lock ? $this->wallets($ids) : User::query()->whereKey($ids)->get();

        return $wallets->mapWithKeys(fn (User $wallet): array => [$wallet->id => $this->available($wallet, lockDebt: $lock)])->all();
    }

    /** @return array<string, mixed> */
    public function liengView(Hand|PhomHand|PokerHand $hand, ?int $viewer): array
    {
        return $hand->view($viewer, $viewer === $hand->store()['turn'] ? $this->liengBalances($hand) : []);
    }

    public function syncPhom(Hand|PhomHand|PokerHand $hand): void
    {
        if (! $hand instanceof PhomHand || ! $hand->usesWallet() || $hand->nextAt() !== null) {
            return;
        }
        $state = $hand->store();
        if (isset($state['posted']) && count(Settlement::charges($state)) > count($state['posted'])) {
            $this->settleLieng($state['id'], $hand);
        }
    }

    /**
     * The room or solo wager is locked by the caller. The durable hand carries
     * the paid prefix, including zero/partial payments, across retries.
     *
     * @param  Collection<int,LiengWager>  $wagers
     */
    private function postPhom(?PhomHand $hand, Collection $wagers): void
    {
        $first = $wagers->firstOrFail();
        $id = $first->match_id;
        $state = $hand?->store();
        $finished = $hand === null || $hand->nextAt() !== null;
        $seats = $state['seats'] ?? [];
        $ids = [];
        foreach ($wagers as $wager) {
            if ($wager->user_id !== null) {
                $ids[] = $wager->user_id;
            }
        }
        $adminId = $first->bot_funded ? (int) DB::table('bot_funds')->where('match_id', $id)->value('admin_id') : null;
        $wallets = $this->wallets($adminId === null ? $ids : [...$ids, $adminId]);
        $admin = $adminId === null ? null : $wallets->findOrFail($adminId);
        $accounts = VietcoinAccount::query()->whereIn('user_id', $ids)->pluck('number', 'user_id');
        $parties = $bots = [];
        foreach ($seats as $i => $seat) {
            $parties[$i] = VietcoinStatement::party($seat['name'].($seat['bot'] ? ' · Máy' : ''), $seat['id'], $accounts->get($seat['id']), $seat['botId'] ?? null);
            if (isset($seat['botId'])) {
                $bots[$seat['botId']] = ['out' => [], 'in' => []];
            }
        }

        if ($hand !== null) {
            if (! isset($state['posted']) || $state['id'] !== $id) {
                throw new LogicException('Invalid Phỏm payment state.');
            }
            // A final take may trigger đền in the same action. Price it after
            // recording what actually changed hands, even on a partial take.
            $seq = count($state['posted']);
            while (($charge = Settlement::charges($hand->store())[$seq] ?? null) !== null) {
                $from = $parties[$charge['from']];
                $to = $parties[$charge['to']];
                $payer = $from['userId'] === null ? null : $wallets->find($from['userId']);
                $recipient = $to['userId'] === null ? null : $wallets->find($to['userId']);
                $amount = $charge['amount'];
                if (! isset($from['botId'])) {
                    $amount = min($amount, $payer ? max(0, $this->available($payer, lockDebt: true)) : 0);
                }
                if (! isset($to['botId'])) {
                    $amount = min($amount, $recipient ? self::MAX_BALANCE - $recipient->vietcoin_balance : 0);
                }
                if ($amount > 0 && (isset($from['botId']) || isset($to['botId']))) {
                    $amount = VietcoinAccountant::payPhomBots($id, $seq, $from, $to, $amount, $admin ?? throw new LogicException('Missing Phỏm sponsor.'));
                }
                $key = "phom:{$id}:{$seq}:{$charge['reason']}";
                if ($amount > 0 && $payer !== null) {
                    VietcoinAccountant::post($payer, $key.':out', 'phom_loss', 'phom', -$amount, counterparty: $to);
                }
                if ($amount > 0 && $recipient !== null) {
                    VietcoinAccountant::post($recipient, $key.':in', 'win', 'phom', $amount, counterparty: $from);
                }
                if ($amount < $charge['amount']) {
                    $charge['due'] = $charge['amount'];
                    $charge['amount'] = $amount;
                }
                $hand->recordPayment($charge);
                $seq++;
            }
        }
        $settlement = $hand?->settlement();
        $winner = $seats[$state['winner'] ?? -1] ?? null;
        foreach ($wagers as $wager) {
            $seat = $wager->user_id === null ? null : $hand?->viewersSeat($wager->user_id);
            $debit = $settlement['debits'][$seat] ?? $wager->committed;
            $credit = $settlement['awards'][$seat] ?? $wager->payout;
            $wager->update([
                'committed' => $debit, 'payout' => $credit,
                'winner_id' => $winner['id'] ?? null, 'winner_bot_id' => $winner['botId'] ?? null,
                'status' => ! $finished ? 'held' : ($credit > 0 ? 'paid' : ($debit > 0 ? 'lost' : 'refunded')),
                'solo_hand' => $finished || $wager->room_id !== null ? null : $hand->store(),
            ]);
        }
        if (! $finished) {
            return;
        }
        if ($first->bot_funded) {
            VietcoinAccountant::settleBots($id, $bots, $hand === null);
        }
        $outcomes = [];
        foreach ($seats as $i => $seat) {
            if (isset($seat['botId'])) {
                $outcomes[$seat['botId']] = $settlement['awards'][$i] - $settlement['debits'][$i];
            }
        }
        BotPerformance::record($outcomes, count($seats));
    }

    public function finishLieng(Hand|PhomHand|PokerHand $hand): void
    {
        $state = $hand->store();
        if ($state['stake'] > 0 && $hand->nextAt() !== null) {
            $this->settleLieng($state['id'], $hand);
        }
    }

    public function closeSoloLieng(Hand|PhomHand|PokerHand $hand): void
    {
        if ($hand->usesWallet() && $hand->nextAt() === null) {
            $hand->leave(0);
            $hand->finishDepartedTable();
        }
        $this->finishLieng($hand);
    }

    public function settleLieng(string $id, Hand|PhomHand|PokerHand|null $hand = null): void
    {
        $wagers = LiengWager::query()->where('match_id', $id)->where('status', 'held')->orderBy('id')->lockForUpdate()->get();
        if ($wagers->isEmpty()) {
            return;
        }
        if ($wagers->first()->game === 'phom' && $wagers->first()->reserved === 0) {
            $this->postPhom($hand instanceof PhomHand ? $hand : null, $wagers);

            return;
        }
        $ids = [];
        foreach ($wagers as $wager) {
            if ($wager->user_id !== null) {
                $ids[] = $wager->user_id;
            }
        }
        $wallets = $this->wallets($ids);
        $botWager = $wagers->first(fn (LiengWager $wager): bool => $wager->bot_count > 0);
        $funded = (bool) $wagers->first()->bot_funded;
        // A cancelled hand or an old hand without a funded bot stack can only return deposits.
        if ($wallets->count() !== $wagers->count() || $hand?->nextAt() === null || ($hand->botReserve() > 0 && ! $funded && $botWager === null)) {
            $hand = null;
        }
        $state = $hand?->store();
        $seats = $state['seats'] ?? [];
        $owners = [];
        foreach ($seats as $index => $seat) {
            $owners[$index] = $seat['bot'] ? $botWager?->user_id : $seat['id'];
        }
        $winner = isset($state['winner']) ? $owners[$state['winner']] : null;
        $winningBot = isset($state['winner']) ? ($seats[$state['winner']]['botId'] ?? null) : null;
        $settlement = $hand?->settlement();
        $accounts = VietcoinAccount::query()->whereIn('user_id', $ids)->pluck('number', 'user_id');
        $total = 0;
        if ($funded) {
            /** @var array<string,array{out:list<array{amount:int,party:Party}>,in:list<array{amount:int,party:Party}>}> $flows */
            $flows = [];
            $parties = [];
            foreach ($seats as $i => $seat) {
                $parties[$i] = VietcoinStatement::party($seat['name'].($seat['bot'] ? ' · Máy' : ''), $owners[$i], $accounts->get($owners[$i]), $seat['botId'] ?? null);
                if (isset($seat['botId'])) {
                    $flows[$seat['botId']] = ['out' => [], 'in' => []];
                }
            }
            foreach ($settlement['sources'] ?? [] as $to => $sources) {
                foreach ($sources as $from => $value) {
                    if ($from === $to) {
                        continue;
                    }
                    if (isset($seats[$from]['botId'],$flows[$seats[$from]['botId']])) {
                        $flows[$seats[$from]['botId']]['out'][] = ['amount' => $value, 'party' => $parties[$to]];
                    }
                    if (isset($seats[$to]['botId'],$flows[$seats[$to]['botId']])) {
                        $flows[$seats[$to]['botId']]['in'][] = ['amount' => $value, 'party' => $parties[$from]];
                    }
                }
            }
            foreach ($seats as $i => $seat) {
                if (! isset($seat['botId'])) {
                    continue;
                }
                $flow = $flows[$seat['botId']];
                if (array_sum(array_column($flow['in'], 'amount')) - array_sum(array_column($flow['out'], 'amount'))
                    !== ($settlement['awards'][$i] ?? 0) + ($settlement['refunds'][$i] ?? 0) - $seat['paid']) {
                    throw new LogicException('Bot seat mismatch.');
                }
            }
            $total = VietcoinAccountant::settleBots($id, $flows, $hand === null);
        }
        foreach ($wagers as $wager) {
            $wallet = $wager->user_id === null ? null : $wallets->find($wager->user_id);
            $committed = $payout = $ownStake = 0;
            $sources = [];
            // Legacy hands can still have one aggregate admin wager.
            foreach ($seats as $index => $seat) {
                if ($owners[$index] !== $wager->user_id || $wager->user_id === null) {
                    continue;
                }
                $committed += $seat['paid'] - ($settlement['refunds'][$index] ?? 0);
                $payout += $settlement['awards'][$index] ?? 0;
                foreach ($settlement['sources'][$index] ?? [] as $source => $amount) {
                    if ($owners[$source] === $wager->user_id) {
                        $ownStake += $amount;
                    } else {
                        $sources[$source] = ($sources[$source] ?? 0) + $amount;
                    }
                }
            }
            $refund = $wager->reserved - $committed;
            if ($committed < 0 || $refund < 0 || $payout !== $ownStake + array_sum($sources)) {
                throw new LogicException('Invalid Liêng settlement.');
            }
            $total += $payout - $committed;
            if ($wallet !== null) {
                if ($refund > 0) {
                    VietcoinAccountant::post($wallet, "unused:{$id}:{$wallet->id}", 'refund', $wager->game, $refund);
                }
                if ($ownStake > 0) {
                    VietcoinAccountant::post($wallet, "return:{$id}:{$wallet->id}", 'stake_return', $wager->game, $ownStake);
                }
                foreach ($sources as $source => $amount) {
                    $payer = $seats[$source];
                    $party = VietcoinStatement::party(
                        $payer['bot'] ? $payer['name'].' · Máy' : $payer['name'],
                        $owners[$source], $accounts->get($owners[$source]), $payer['botId'] ?? null,
                    );
                    VietcoinAccountant::post($wallet, "settle:{$id}:{$wallet->id}:{$source}", 'win', $wager->game, $amount, counterparty: $party);
                }
            }
            // Side pots and splits can pay a different player than the main pot.
            $individualWin = $payout > 0 && ($wager->game === 'poker' || (! $funded && $wager->game !== 'phom'));
            $wager->update([
                'status' => $payout > 0 ? 'paid' : ($committed === 0 ? 'refunded' : 'lost'),
                'winner_id' => $individualWin ? $wager->user_id : $winner,
                'committed' => $committed, 'payout' => $payout,
                'winner_bot_id' => $individualWin && ($wager->game === 'poker' || $wager->user_id !== $winner) ? null : $winningBot,
                'solo_hand' => null,
            ]);
        }
        if ($total !== 0) {
            throw new LogicException('Liêng awards must equal funded stakes.');
        }
        $outcomes = [];
        foreach ($seats as $index => $seat) {
            if ($seat['bot'] && isset($seat['botId'])) {
                $outcomes[$seat['botId']] = ($settlement['awards'][$index] ?? 0)
                    + ($settlement['refunds'][$index] ?? 0) - $seat['paid'];
            }
        }
        BotPerformance::record($outcomes, count($seats));
    }

    /** @return array{wager: WagerView|null, walletBalance: int|null, guestReward: int|null} */
    public function liengProps(Request $request, ?string $matchId, string $game = 'lieng'): array
    {
        $user = $request->user();
        $wager = $user !== null && $matchId !== null
            ? LiengWager::query()->where('match_id', $matchId)->where('user_id', $user->id)->first() : null;
        $reward = $user === null ? $this->guestReward($request) : null;

        return [
            'walletBalance' => $this->balance($user),
            'guestReward' => $reward !== null && $reward['game'] === $game ? $reward['amount'] : null,
            'wager' => $wager === null || ($wager->game === 'phom' && $wager->reserved === 0 && $wager->status === 'held') ? null : [
                'stake' => $wager->status === 'held' ? $wager->reserved : $wager->committed,
                'status' => $wager->status,
                'payout' => $wager->status === 'refunded' ? $wager->reserved : $wager->payout,
            ],
        ];
    }

    public function reconcileLieng(): void
    {
        $ids = LiengWager::query()->where('status', 'held')
            ->where(fn ($query) => $query->where('expires_at', '<=', now())
                ->orWhere(fn ($room) => $room->whereNull('expires_at')->whereNull('room_id')))
            ->distinct()->limit(100)->pluck('match_id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id): void {
                $wager = LiengWager::query()->where('match_id', $id)->where('status', 'held')
                    ->orderBy('bot_count')->lockForUpdate()->first();
                if ($wager === null || ($wager->expires_at === null ? $wager->room_id !== null : $wager->expires_at->gt(now()))) {
                    return;
                }
                if ($wager->solo_hand !== null) {
                    $this->closeSoloLieng(Hand::restore($wager->solo_hand));
                } else {
                    $this->settleLieng($id);
                }
                if ($wager->bot_funded) {
                    VietcoinAccountant::collectBots($id);
                }
            }, 3);
        }
    }

    public function previewTransfer(User $user, string $account, int $amount): User
    {
        $this->assertTransferAllowed($user->id);
        $recipientId = $this->accountOwner($account);
        $recipient = $recipientId === null ? null : User::query()->find($recipientId);
        if ($recipient === null || $recipient->id === $user->id) {
            $this->invalidRecipient($user->id, $recipientId);
        }
        $this->validateTransferBalances($this->balance($user) ?? 0, $recipient->vietcoin_balance, $amount);

        return $recipient;
    }

    /**
     * @param  'transfer'|'loan'|'repayment'  $purpose
     * @return array{transfer: VietcoinTransfer, balance: int}
     */
    public function transfer(User $user, string $requestId, string $account, int $amount, ?string $note, string $purpose = 'transfer'): array
    {
        $senderAccount = VietcoinAccount::numberFor($user->id);
        $recipientId = $this->accountOwner($account);

        return DB::transaction(function () use ($user, $requestId, $account, $amount, $note, $senderAccount, $recipientId, $purpose) {
            $wallets = $this->wallets($recipientId === null ? [$user->id] : [$user->id, $recipientId]);
            $sender = $wallets->find($user->id);
            abort_if($sender === null, 401);

            // Once the sender's row is locked, retries can safely see a committed transfer.
            $existing = VietcoinTransfer::query()->where('sender_id', $sender->id)
                ->where('request_id', $requestId)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_if(
                    $existing->recipient_account !== $account || $existing->amount !== $amount || $existing->note !== $note,
                    409, 'Yêu cầu chuyển khoản đã được dùng với thông tin khác.',
                );

                return ['transfer' => $existing, 'balance' => $sender->vietcoin_balance];
            }
            if ($purpose !== 'repayment') {
                $this->assertTransferAllowed($sender->id, lock: true);
            }

            $recipient = $recipientId === null ? null : $wallets->find($recipientId);
            if ($recipient === null || $recipient->id === $sender->id) {
                $this->invalidRecipient($sender->id, $recipientId);
            }
            $this->validateTransferBalances($sender->vietcoin_balance, $recipient->vietcoin_balance, $amount);

            $transfer = VietcoinTransfer::query()->create([
                'id' => (string) Str::uuid(), 'request_id' => $requestId,
                'sender_id' => $sender->id, 'sender_name' => $sender->name, 'sender_account' => $senderAccount,
                'recipient_id' => $recipient->id, 'recipient_name' => $recipient->name, 'recipient_account' => $account,
                'amount' => $amount, 'note' => $note,
            ]);
            VietcoinAccountant::post($sender, "transfer:{$transfer->id}:out", 'transfer', null, -$amount, $transfer->id);
            VietcoinAccountant::post($recipient, "transfer:{$transfer->id}:in", 'transfer', null, $amount, $transfer->id, $purpose !== 'loan');

            return ['transfer' => $transfer, 'balance' => $sender->vietcoin_balance];
        }, 3);
    }

    private function assertTransferAllowed(int $id, bool $lock = false): void
    {
        if (Loans::hasDebt($id, $lock)) {
            throw ValidationException::withMessages(['account' => 'Bạn đang có dư nợ Vietcoin. Chuyển khoản sẽ mở lại khi đã trả hết.']);
        }
    }

    private function accountOwner(string $account): ?int
    {
        return VietcoinAccount::query()->whereKey($account)->value('user_id');
    }

    private function invalidRecipient(int $sender, ?int $recipient): never
    {
        throw ValidationException::withMessages([
            'account' => $sender === $recipient
                ? 'Hãy nhập số tài khoản của người nhận.'
                : 'Không tìm thấy số tài khoản Vietcoin này.',
        ]);
    }

    private function validateTransferBalances(int $senderBalance, int $recipientBalance, int $amount): void
    {
        if ($amount < 1 || $amount > $senderBalance) {
            throw ValidationException::withMessages([
                'amount' => $amount < 1 ? 'Số tiền chuyển phải lớn hơn 0.' : 'Số dư Vietcoin không đủ để chuyển.',
            ]);
        }
        if ($recipientBalance > self::MAX_BALANCE - $amount) {
            throw ValidationException::withMessages(['amount' => 'Số tiền vượt giới hạn số dư của tài khoản nhận.']);
        }
    }

    private function activeAdminId(): ?int
    {
        return User::query()->where('is_admin', true)->whereNull('blocked_at')->value('id');
    }

    private function hold(string $id, string $game, int $amount, int $first, ?int $second, ?int $room = null, ?string $previous = null, ?string $botId = null): void
    {
        $solo = $room === null;
        $other = $second ?? VietcoinAccountant::sponsor([$first]);
        $wallets = $this->wallets([$first, $other]);
        if ($wallets->count() !== 2 || $this->available($wallets->findOrFail($first), true) < $amount
            || (! $solo && $this->available($wallets->findOrFail($other), true) < $amount)) {
            throw ValidationException::withMessages([
                'stake' => $solo ? 'Số dư Vietcoin không đủ mức cược này.' : 'Một trong hai người không đủ Vietcoin cho mức cược của phòng.',
            ]);
        }
        $bot = $solo ? GameBots::opponent($game, $id, $botId)['id'] : null;
        if ($bot !== null) {
            VietcoinAccountant::allocate($wallets->findOrFail($other), $game, $id, [$bot], $amount, $first, null, $previous);
        }
        VietcoinWager::query()->create([
            'id' => $id, 'game' => $game, 'room_id' => $room, 'first_user_id' => $first,
            'second_user_id' => $second, 'amount' => $amount, 'status' => 'held',
            'bot_id' => $bot, 'bot_funded' => $solo,
            'expires_at' => $solo ? now()->addSeconds(self::SOLO_PRESENCE_SECONDS) : null,
        ]);
        foreach ([$first, $second] as $player) {
            if ($player !== null) {
                VietcoinAccountant::post($wallets->findOrFail($player), "hold:{$id}:{$player}", 'hold', $game, -$amount);
            }
        }
    }

    private function resolveBotDuel(VietcoinWager $wager, ?int $winner, bool $refund): void
    {
        $player = $wager->first_user_id ?? throw new LogicException('Missing player');
        $bot = $wager->bot_id ?? throw new LogicException('Missing bot');
        $id = $wager->id;
        $amount = $wager->amount;
        $wallet = $this->wallets([$player])->findOrFail($player);
        $won = $winner === $player;
        if ($wager->expires_at?->lte(now())) {
            $refund = $won = false;
        }
        $in = $out = [];
        if ($refund) {
            VietcoinAccountant::post($wallet, "settle:{$id}:{$player}", 'refund', $wager->game, $amount);
        } else {
            $leg = ['amount' => $amount, 'party' => VietcoinStatement::party($wallet->name, $player, VietcoinAccount::numberFor($player))];
            if ($won) {
                $out[] = $leg;
                $party = VietcoinStatement::party(GameBots::label($wager->game, $bot), null, null, $bot);
                VietcoinAccountant::post($wallet, "return:{$id}:{$player}", 'stake_return', $wager->game, $amount);
                VietcoinAccountant::post($wallet, "settle:{$id}:{$player}", 'win', $wager->game, $amount, counterparty: $party);
            } else {
                $in[] = $leg;
            }
        }
        $net = VietcoinAccountant::settleBots($id, [$bot => compact('in', 'out')]);
        if ($net !== ($refund ? 0 : ($won ? -$amount : $amount))) {
            throw new LogicException('Unbalanced duel.');
        }
        BotPerformance::record([$bot => $net], 2);
        $wager->update(['winner_id' => ! $refund && $won ? $player : null, 'status' => $refund ? 'refunded' : ($won ? 'paid' : 'lost')]);
    }

    private function locked(string $id): ?VietcoinWager
    {
        return VietcoinWager::query()->where('status', 'held')->lockForUpdate()->find($id);
    }

    private function resolve(VietcoinWager $wager, ?int $winner, bool $refund): void
    {
        if ($wager->bot_funded) {
            $this->resolveBotDuel($wager, $winner, $refund);

            return;
        }
        $solo = $wager->expires_at !== null;
        if ($solo && $wager->second_user_id === null) {
            // A pre-deployment game has no matching deposit from the bot.
            $refund = true;
        } elseif ($wager->expires_at?->lte(now())) {
            $refund = false;
            $winner = $wager->second_user_id;
        } elseif ($solo && ! $refund && $winner === null) {
            $winner = $wager->second_user_id;
        }
        $paid = ! $refund && $winner !== null;
        $returned = $refund;
        if ($paid || $returned) {
            $wallets = $this->wallets(array_values(array_filter([$wager->first_user_id, $wager->second_user_id])));
            if ($returned) {
                foreach ($wallets as $wallet) {
                    VietcoinAccountant::post($wallet, "settle:{$wager->id}:{$wallet->id}", 'refund', $wager->game, $wager->amount);
                }
            } elseif (($wallet = $wallets->find($winner)) !== null) {
                $opponentId = $winner === $wager->first_user_id ? $wager->second_user_id : $wager->first_user_id;
                $opponent = $wallets->find($opponentId);
                $againstBot = $solo && $opponentId === $wager->second_user_id;
                $party = VietcoinStatement::party(
                    $againstBot ? GameBots::label($wager->game, $wager->bot_id) : ($opponent->name ?? 'Tài khoản đã đóng'),
                    $opponentId, VietcoinAccount::query()->where('user_id', $opponentId)->value('number'), $againstBot ? $wager->bot_id : null,
                );
                VietcoinAccountant::post($wallet, "return:{$wager->id}:{$wallet->id}", 'stake_return', $wager->game, $wager->amount);
                VietcoinAccountant::post($wallet, "settle:{$wager->id}:{$wallet->id}", 'win', $wager->game, $wager->amount, counterparty: $party);
            }
        }

        if ($solo && $wager->bot_id !== null && $wager->second_user_id !== null) {
            BotPerformance::record([$wager->bot_id => $returned ? 0 : ($winner === $wager->second_user_id ? 1 : -1)], 2);
        }
        $wager->update([
            'winner_id' => $paid ? $winner : null,
            'status' => $returned ? 'refunded' : ($paid && (! $solo || $winner === $wager->first_user_id) ? 'paid' : 'lost'),
        ]);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, User>
     */
    private function wallets(array $ids): Collection
    {
        $wallets = User::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        VietcoinAccountant::verify($wallets);

        return $wallets;
    }
}

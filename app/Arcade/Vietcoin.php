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
use App\Pool\PoolMatch;
use App\Xiangqi\XiangqiMatch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * @phpstan-type GuestReward array{id: string, game: 'chess'|'pool'|'xiangqi'|'lieng', amount: int}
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

    public const MAX_STAKE = 4_294_967_295;

    /** @return list<string> */
    public static function stakeRules(): array
    {
        return ['sometimes', 'integer:strict', 'min:0', 'max:'.self::MAX_STAKE];
    }

    public static function confirmSolo(Request $request, string $game, string $id): void
    {
        if ($request->session()->get($game.'.preview') === $id) {
            throw ValidationException::withMessages(['stake' => 'Hãy xác nhận thiết lập và mức cược trước khi chơi.']);
        }
    }

    public function checkBalance(?User $user, int $stake): void
    {
        if ($stake > 0 && $stake > ($this->balance($user) ?? 0)) {
            throw ValidationException::withMessages(['stake' => 'Số dư Vietcoin không đủ mức cược này.']);
        }
    }

    public function startSolo(Request $request, string $game, string $id, ?string $previous, string $mode, int $stake): void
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

        DB::transaction(function () use ($user, $game, $id, $previous, $stake) {
            if ($previous !== null) {
                $held = $this->locked($previous);
                if ($held !== null && $held->expires_at !== null && $held->first_user_id === $user->id) {
                    $this->resolve($held, null, refund: false);
                }
            }
            if ($stake > 0) {
                $this->hold($id, $game, $stake, $user->id, $this->botWalletId([$user->id]));
            }
        }, 3);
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
                        if ($held !== null) {
                            $this->resolve($held, null, refund: $held->expires_at === null);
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
            $bot = $reward['game'] === 'lieng' ? null : GameBots::opponent($reward['game'], $id);
            $this->record($wallet, 'guest:'.$id, 'guest_win', $reward['game'], self::GUEST_REWARD,
                counterparty: VietcoinStatement::party($bot === null ? 'Máy Liêng' : $bot['name'].' · Máy',
                    $adminId, VietcoinAccount::numberFor($adminId), $bot['id'] ?? null));
            $this->record($admin, 'guest:'.$id.':out', 'guest_reward', $reward['game'], -self::GUEST_REWARD,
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
    public function holdLieng(Hand $hand, array $ids, ?int $room = null): bool
    {
        $state = $hand->store();
        $id = $state['id'];
        $amount = $state['stake'];
        if ($amount === 0) {
            return true;
        }
        // Reserve the entire playable stack for every bot before anyone sees cards.
        $reserve = $hand->botReserve();
        $adminId = $reserve > 0 ? $this->botWalletId($ids) : null;
        $wallets = $this->wallets($adminId === null ? $ids : [...$ids, $adminId]);
        if ($wallets->count() !== count($ids) + (int) ($adminId !== null)) {
            return false;
        }
        $allIn = [];
        foreach ($wallets as $wallet) {
            $available = $this->available($wallet, lockDebt: true);
            if ($wallet->id === $adminId) {
                if ($available < $reserve) {
                    throw ValidationException::withMessages(['stake' => 'Quỹ máy không đủ Vietcoin. Hãy giảm cọc hoặc số máy.']);
                }

                continue;
            }
            if ($available < $amount) {
                return false;
            }
            if ($available === $amount) {
                $allIn[] = $wallet->id;
            }
        }
        $hand->startWalletTurns($allIn);
        $botSeats = array_filter($state['seats'], fn (array $seat): bool => $seat['bot']);
        foreach ($wallets as $wallet) {
            $bots = $wallet->id === $adminId;
            $held = $bots ? $reserve : $amount;
            LiengWager::query()->create([
                'match_id' => $id, 'user_id' => $wallet->id, 'room_id' => $room,
                'bot_count' => $bots ? count($botSeats) : 0,
                'bot_ids' => $bots ? array_column($botSeats, 'botId') : null,
                'reserved' => $held, 'expires_at' => $room === null ? now()->addDay() : null,
                'solo_hand' => $room === null && ! $bots ? $hand->store() : null,
            ]);
            $this->record($wallet, "hold:{$id}:{$wallet->id}", 'hold', 'lieng', -$held);
        }

        return true;
    }

    // The caller serializes the hand and settles it in the same transaction.
    public function playLieng(Hand $hand, int $seat, string $action, ?int $amount): void
    {
        if (! $hand->usesWallet() || $action === 'fold' || $action === 'check') {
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
            $this->record($wallet, "hold:{$id}:{$wallet->id}:{$state['version']}", 'hold', 'lieng', -$delta);
            $wager->update(['reserved' => $wager->reserved + $delta]);
        }
    }

    /** @return list<int> */
    private function liveLiengPlayers(Hand $hand): array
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
    public function liengBalances(Hand $hand, bool $lock = false): array
    {
        if (! $hand->usesWallet() || $hand->nextAt() !== null) {
            return [];
        }
        $ids = $this->liveLiengPlayers($hand);
        $wallets = $lock ? $this->wallets($ids) : User::query()->whereKey($ids)->get();

        return $wallets->mapWithKeys(fn (User $wallet): array => [$wallet->id => $this->available($wallet, lockDebt: $lock)])->all();
    }

    /** @return array<string, mixed> */
    public function liengView(Hand $hand, ?int $viewer): array
    {
        return $hand->view($viewer, $viewer === $hand->store()['turn'] ? $this->liengBalances($hand) : []);
    }

    public function finishLieng(Hand $hand): void
    {
        $state = $hand->store();
        if ($state['stake'] > 0) {
            $this->settleLieng($state['id'], $hand);
        }
    }

    public function closeSoloLieng(Hand $hand): void
    {
        if ($hand->usesWallet() && $hand->nextAt() === null) {
            $hand->leave(0);
            $hand->finishDepartedTable();
        }
        $this->finishLieng($hand);
    }

    public function settleLieng(string $id, ?Hand $hand = null): void
    {
        $wagers = LiengWager::query()->where('match_id', $id)->where('status', 'held')->orderBy('id')->lockForUpdate()->get();
        if ($wagers->isEmpty()) {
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
        // A cancelled hand or an old hand without a funded bot stack can only return deposits.
        if ($wallets->count() !== $wagers->count() || $hand?->nextAt() === null || ($hand->botReserve() > 0 && $botWager === null)) {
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
        foreach ($wagers as $wager) {
            $wallet = $wager->user_id === null ? null : $wallets->find($wager->user_id);
            $committed = $payout = $ownStake = 0;
            $sources = [];
            // Bot seats keep independent hands and side pots but share one funding wallet.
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
                    $this->record($wallet, "unused:{$id}:{$wallet->id}", 'refund', 'lieng', $refund);
                }
                if ($ownStake > 0) {
                    $this->record($wallet, "return:{$id}:{$wallet->id}", 'stake_return', 'lieng', $ownStake);
                }
                foreach ($sources as $source => $amount) {
                    $payer = $seats[$source];
                    $party = VietcoinStatement::party(
                        $payer['bot'] ? $payer['name'].' · Máy' : $payer['name'],
                        $owners[$source], $accounts->get($owners[$source]), $payer['botId'] ?? null,
                    );
                    $this->record($wallet, "settle:{$id}:{$wallet->id}:{$source}", 'win', 'lieng', $amount, counterparty: $party);
                }
            }
            $wager->update([
                'status' => $payout > 0 ? 'paid' : ($committed === 0 ? 'refunded' : 'lost'),
                'winner_id' => $payout > 0 ? $wager->user_id : $winner, 'committed' => $committed, 'payout' => $payout,
                'winner_bot_id' => $payout === 0 || $wager->user_id === $winner ? $winningBot : null,
                'solo_hand' => null,
            ]);
        }
        if ($total !== 0) {
            throw new LogicException('Liêng awards must equal funded stakes.');
        }
    }

    /** @return array{wager: WagerView|null, walletBalance: int|null, guestReward: int|null} */
    public function liengProps(Request $request, ?string $matchId): array
    {
        $user = $request->user();
        $wager = $user !== null && $matchId !== null
            ? LiengWager::query()->where('match_id', $matchId)->where('user_id', $user->id)->first() : null;
        $reward = $user === null ? $this->guestReward($request) : null;

        return [
            'walletBalance' => $this->balance($user),
            'guestReward' => $reward !== null && $reward['game'] === 'lieng' ? $reward['amount'] : null,
            'wager' => $wager === null ? null : [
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
                if ($wager?->solo_hand !== null) {
                    $this->closeSoloLieng(new Hand($wager->solo_hand));
                } else {
                    $this->settleLieng($id);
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
            VietcoinAccountant::verifyTransfer($sender, $recipient);

            $transfer = VietcoinTransfer::query()->create([
                'id' => (string) Str::uuid(), 'request_id' => $requestId,
                'sender_id' => $sender->id, 'sender_name' => $sender->name, 'sender_account' => $senderAccount,
                'recipient_id' => $recipient->id, 'recipient_name' => $recipient->name, 'recipient_account' => $account,
                'amount' => $amount, 'note' => $note,
            ]);
            $this->record($sender, "transfer:{$transfer->id}:out", 'transfer', null, -$amount, $transfer->id);
            $this->record($recipient, "transfer:{$transfer->id}:in", 'transfer', null, $amount, $transfer->id, $purpose !== 'loan');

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

    /** @param list<int> $players */
    private function botWalletId(array $players): int
    {
        $id = $this->activeAdminId();
        if ($id === null || in_array($id, $players, true)) {
            throw ValidationException::withMessages([
                'stake' => $id === null ? 'Quỹ máy chưa sẵn sàng. Hãy chơi thử với mức cược 0.'
                    : 'Tài khoản quản trị không thể đặt cược với máy dùng chung ví.',
            ]);
        }

        return $id;
    }

    private function hold(string $id, string $game, int $amount, int $first, int $second, ?int $room = null): void
    {
        $ids = [$first, $second];
        $wallets = $this->wallets($ids);
        if ($room === null && $this->available($wallets->findOrFail($second), lockDebt: true) < $amount) {
            throw ValidationException::withMessages(['stake' => 'Quỹ máy không đủ Vietcoin. Hãy chọn mức cược thấp hơn.']);
        }
        if ($wallets->count() !== count($ids) || $wallets->contains(fn (User $wallet) => $this->available($wallet, lockDebt: true) < $amount)) {
            throw ValidationException::withMessages([
                'stake' => $room === null ? 'Số dư Vietcoin không đủ mức cược này.' : 'Một trong hai người không đủ Vietcoin cho mức cược của phòng.',
            ]);
        }
        VietcoinWager::query()->create([
            'id' => $id, 'game' => $game, 'room_id' => $room, 'first_user_id' => $first,
            'second_user_id' => $second, 'amount' => $amount, 'status' => 'held',
            'bot_id' => $room === null ? GameBots::opponent($game, $id)['id'] : null,
            'expires_at' => $room === null ? now()->addDay() : null,
        ]);
        foreach ($wallets as $wallet) {
            $this->record($wallet, "hold:{$id}:{$wallet->id}", 'hold', $game, -$amount);
        }
    }

    private function locked(string $id): ?VietcoinWager
    {
        return VietcoinWager::query()->where('status', 'held')->lockForUpdate()->find($id);
    }

    private function resolve(VietcoinWager $wager, ?int $winner, bool $refund): void
    {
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
                    $this->record($wallet, "settle:{$wager->id}:{$wallet->id}", 'refund', $wager->game, $wager->amount);
                }
            } elseif (($wallet = $wallets->find($winner)) !== null) {
                $opponentId = $winner === $wager->first_user_id ? $wager->second_user_id : $wager->first_user_id;
                $opponent = $wallets->find($opponentId);
                $againstBot = $solo && $opponentId === $wager->second_user_id;
                $party = VietcoinStatement::party(
                    $againstBot ? GameBots::label($wager->game, $wager->bot_id) : ($opponent->name ?? 'Tài khoản đã đóng'),
                    $opponentId, VietcoinAccount::query()->where('user_id', $opponentId)->value('number'), $againstBot ? $wager->bot_id : null,
                );
                $this->record($wallet, "return:{$wager->id}:{$wallet->id}", 'stake_return', $wager->game, $wager->amount);
                $this->record($wallet, "settle:{$wager->id}:{$wallet->id}", 'win', $wager->game, $wager->amount, counterparty: $party);
            }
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
        return User::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
    }

    /** @param Party|null $counterparty */
    private function record(User $wallet, string $key, string $kind, ?string $game, int $delta, ?string $transferId = null, bool $checkDebt = true, ?array $counterparty = null): void
    {
        $balance = $wallet->vietcoin_balance + $delta;
        if ($balance < 0) {
            throw new LogicException('Vietcoin ledger cannot post a negative balance.');
        }
        $inserted = VietcoinEntry::query()->insertOrIgnore([
            'user_id' => $wallet->id, 'event_key' => $key, 'kind' => $kind, 'game' => $game, 'transfer_id' => $transferId,
            'delta' => $delta, 'balance_after' => $balance,
            'counterparty' => $counterparty === null ? null : json_encode($counterparty, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($inserted !== 1) {
            // A retry must be handled before posting any part of the transaction.
            throw new LogicException('Duplicate Vietcoin ledger entry.');
        }
        $wallet->vietcoin_balance = $balance;
        $collect = $delta > 0 && $checkDebt && Loans::hasDebt($wallet->id, lock: true);
        if ($collect) {
            $wallet->vietcoin_debt_credit_id = VietcoinEntry::query()->where('event_key', $key)->value('id');
        }
        $wallet->save();
        if ($collect) {
            DB::afterCommit(function () use ($wallet): void {
                try {
                    app(Loans::class)->collect($wallet->id);
                } catch (Throwable $error) {
                    // The credit and pending collection are already committed.
                    report($error);
                }
            });
        }

    }
}

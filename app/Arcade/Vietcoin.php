<?php

namespace App\Arcade;

use App\Chess\ChessMatch;
use App\Models\ChessRoom;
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

/**
 * @phpstan-type GuestReward array{id: string, game: 'chess'|'pool'|'xiangqi', amount: int}
 * @phpstan-type WagerView array{stake: int, status: string, payout: int}
 */
final class Vietcoin
{
    public const OPENING_BALANCE = 10000;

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
        if ($user === null) {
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
                $this->hold($id, $game, $stake, $user->id);
            }
        }, 3);
    }

    public function finishSolo(Request $request, string $game, ChessMatch|PoolMatch|XiangqiMatch $match): void
    {
        $snapshot = $match->snapshot();
        if ($snapshot['mode'] !== 'computer' || $snapshot['status'] === 'playing') {
            return;
        }
        $won = $snapshot['winner'] === $snapshot['playerColor'];
        $user = $request->user();
        if ($user === null) {
            if ($won) {
                $request->session()->put('vietcoin.guestReward', [
                    'id' => $match->id, 'game' => $game, 'amount' => self::GUEST_REWARD,
                ]);
            }

            return;
        }

        DB::transaction(function () use ($match, $user, $won, $snapshot) {
            $held = $this->locked($match->id);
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
            $wallet = User::query()->lockForUpdate()->findOrFail($user->id);
            if (VietcoinEntry::query()->where('user_id', $wallet->id)->where('kind', 'guest_win')->exists()) {
                return false;
            }

            return $this->record($wallet, 'guest:'.$reward['id'], 'guest_win', $reward['game'], self::GUEST_REWARD);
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
    public function playProps(Request $request, string $matchId): array
    {
        $user = $request->user();
        $guestReward = $user === null ? $this->guestReward($request) : null;

        return [
            'wager' => $this->details($matchId, $user),
            'walletBalance' => $this->balance($user),
            'guestReward' => $guestReward !== null && $guestReward['id'] === $matchId ? $guestReward['amount'] : null,
        ];
    }

    public function balance(?User $user): ?int
    {
        return $user === null ? null : User::query()->find($user->id)?->vietcoin_balance;
    }

    public function previewTransfer(User $user, string $account, int $amount): User
    {
        $recipientId = $this->accountOwner($account);
        $recipient = $recipientId === null ? null : User::query()->find($recipientId);
        if ($recipient === null || $recipient->id === $user->id) {
            $this->invalidRecipient($user->id, $recipientId);
        }
        $this->validateTransferBalances($this->balance($user) ?? 0, $recipient->vietcoin_balance, $amount);

        return $recipient;
    }

    /** @return array{transfer: VietcoinTransfer, balance: int} */
    public function transfer(User $user, string $requestId, string $account, int $amount, ?string $note): array
    {
        $senderAccount = VietcoinAccount::numberFor($user->id);
        $recipientId = $this->accountOwner($account);

        return DB::transaction(function () use ($user, $requestId, $account, $amount, $note, $senderAccount, $recipientId) {
            $wallets = $this->wallets($recipientId === null ? [$user->id] : [$user->id, $recipientId]);
            $sender = $wallets->find($user->id);
            abort_if($sender === null, 401);

            // Once the sender's row is locked, retries can safely see a committed transfer.
            $existing = VietcoinTransfer::query()->where('sender_id', $sender->id)
                ->where('request_id', $requestId)->first();
            if ($existing !== null) {
                abort_if(
                    $existing->recipient_account !== $account || $existing->amount !== $amount || $existing->note !== $note,
                    409, 'Yêu cầu chuyển khoản đã được dùng với thông tin khác.',
                );

                return ['transfer' => $existing, 'balance' => $sender->vietcoin_balance];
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
            $debit = $this->record($sender, "transfer:{$transfer->id}:out", 'transfer', null, -$amount, $transfer->id);
            $credit = $this->record($recipient, "transfer:{$transfer->id}:in", 'transfer', null, $amount, $transfer->id);
            if (! $debit || ! $credit) {
                throw new LogicException('The Vietcoin transfer could not be recorded on both accounts.');
            }

            return ['transfer' => $transfer, 'balance' => $sender->vietcoin_balance];
        }, 3);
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

    private function hold(string $id, string $game, int $amount, int $first, ?int $second = null, ?int $room = null): void
    {
        $ids = $second === null ? [$first] : [$first, $second];
        $wallets = $this->wallets($ids);
        if ($wallets->count() !== count($ids) || $wallets->contains(fn (User $wallet) => $wallet->vietcoin_balance < $amount)) {
            throw ValidationException::withMessages([
                'stake' => $second === null ? 'Số dư Vietcoin không đủ mức cược này.' : 'Một trong hai người không đủ Vietcoin cho mức cược của phòng.',
            ]);
        }
        VietcoinWager::query()->create([
            'id' => $id, 'game' => $game, 'room_id' => $room, 'first_user_id' => $first,
            'second_user_id' => $second, 'amount' => $amount, 'status' => 'held',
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
        $expired = $wager->expires_at?->isPast() === true;
        $paid = ! $expired && ! $refund && $winner !== null;
        $returned = ! $expired && $refund;
        $ids = $returned
            ? array_values(array_filter([$wager->first_user_id, $wager->second_user_id]))
            : ($paid ? [$winner] : []);
        foreach ($this->wallets($ids) as $wallet) {
            $this->record($wallet, "settle:{$wager->id}:{$wallet->id}", $returned ? 'refund' : 'win',
                $wager->game, $wager->amount * ($returned ? 1 : 2));
        }

        $wager->update([
            'winner_id' => $paid ? $winner : null,
            'status' => $returned ? 'refunded' : ($paid ? 'paid' : 'lost'),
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

    private function record(User $wallet, string $key, string $kind, ?string $game, int $delta, ?string $transferId = null): bool
    {
        $balance = $wallet->vietcoin_balance + $delta;
        $inserted = VietcoinEntry::query()->insertOrIgnore([
            'user_id' => $wallet->id, 'event_key' => $key, 'kind' => $kind, 'game' => $game, 'transfer_id' => $transferId,
            'delta' => $delta, 'balance_after' => $balance,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($inserted !== 1) {
            return false;
        }
        $wallet->vietcoin_balance = $balance;
        $wallet->save();

        return true;
    }
}

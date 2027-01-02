<?php

namespace App\Lieng;

use App\Arcade\Vietcoin;
use App\Models\LiengLoan;
use App\Models\LiengRoom;
use App\Models\User;
use App\Models\VietcoinAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Loans
{
    public function __construct(private readonly Vietcoin $wallet) {}

    /** @return Builder<LiengLoan> */
    public function pending(LiengRoom $room): Builder
    {
        return LiengLoan::query()->where('room_id', $room->id)
            ->whereIn('status', ['offered', 'requested'])->where('expires_at', '>', now());
    }

    /** @return Builder<LiengLoan> */
    public static function borrowed(int $id): Builder
    {
        return LiengLoan::query()->where('borrower_id', $id)->whereNotNull('lender_id')->where('status', 'active');
    }

    public static function hasDebt(int $id, bool $lock = false): bool
    {
        $debts = self::borrowed($id);

        return $lock ? $debts->lockForUpdate()->first(['id']) !== null : $debts->exists();
    }

    public function offer(LiengRoom $room, User $lender, int $borrowerId, int $amount, int $missing): void
    {
        $this->propose($room, $lender, User::query()->findOrFail($borrowerId), $amount, $missing, 'offered');
    }

    public function request(LiengRoom $room, User $borrower, int $lenderId, int $amount, int $missing): void
    {
        $this->propose($room, User::query()->findOrFail($lenderId), $borrower, $amount, $missing, 'requested');
    }

    private function propose(LiengRoom $room, User $lender, User $borrower, int $amount, int $missing, string $status): void
    {
        $this->validateLender(User::query()->findOrFail($lender->id), $room->requiredBalance(), $amount);
        $current = $this->pending($room)->where('borrower_id', $borrower->id)
            ->where('lender_id', $lender->id)->where('status', $status)->first();
        if ($current?->amount === $amount && $current->matchesShortfall($missing)) {
            return;
        }
        $previous = LiengLoan::query()->where('room_id', $room->id)->where('borrower_id', $borrower->id)
            ->where('status', $status);
        if ($status === 'offered') {
            $previous->where('lender_id', $lender->id);
        }
        $previous->update(['status' => 'cancelled']);
        LiengLoan::query()->create([
            'room_id' => $room->id, 'room_code' => $room->code,
            'lender_id' => $lender->id, 'lender_name' => $lender->name,
            'borrower_id' => $borrower->id, 'borrower_name' => $borrower->name,
            'amount' => $amount, 'shortfall' => $missing, 'status' => $status, 'expires_at' => now()->addSeconds(LiengRoom::PRESENCE_SECONDS),
        ]);
    }

    private function validateLender(User $lender, int $required, int $amount, bool $lock = false): void
    {
        if (self::hasDebt($lender->id, $lock) || $lender->vietcoin_balance - $amount < $required) {
            throw ValidationException::withMessages(['loan' => 'Người cho vay cần đủ Vietcoin để cho vay và giữ mức cọc, đồng thời đã trả hết dư nợ của mình.']);
        }
    }

    // Serialized by the room lock. A stale offer must never debit either wallet.
    public function respond(LiengRoom $room, User $user, string $id, bool $accept): bool
    {
        $query = LiengLoan::query()->whereKey($id)->where('room_id', $room->id)
            ->where(fn (Builder $query) => $query->where('borrower_id', $user->id)->orWhere('lender_id', $user->id));
        $pending = (clone $query)->firstOrFail();
        // Repayment and lending both lock wallet rows before taking a lock on a loan.
        $ids = array_values(array_filter([$pending->borrower_id, $pending->lender_id]));
        $parties = User::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        $loan = $query->lockForUpdate()->firstOrFail();
        if (! in_array($loan->status, ['offered', 'requested'], true)) {
            return $accept ? in_array($loan->status, ['active', 'repaid'], true) : $loan->status === 'declined';
        }
        $respondent = $loan->status === 'requested' ? $loan->lender_id : $loan->borrower_id;
        abort_unless($respondent === $user->id, 403);
        if ($loan->expires_at->lte(now()) || $loan->lender_id === null || $loan->borrower_id === null
            || $room->memberIndex($loan->lender_id) === null || $room->memberIndex($loan->borrower_id) === null
            || ! $room->acceptsFunding()) {
            $loan->update(['status' => 'cancelled']);

            return false;
        }
        if (! $accept) {
            $loan->update(['status' => 'declined']);

            return true;
        }

        $lender = $parties->find($loan->lender_id);
        $borrower = $parties->find($loan->borrower_id);
        $required = $room->requiredBalance();
        $reserved = $borrower === null ? 0 : self::reservedForRepayment($borrower, lock: true);
        if ($borrower === null || $lender === null || ! $loan->matchesShortfall($required - ($borrower->vietcoin_balance - $reserved))) {
            $loan->update(['status' => 'cancelled']);

            return false;
        }
        $this->validateLender($lender, $required, $loan->amount, lock: true);
        if ($borrower->vietcoin_debt_credit_id !== null) {
            if ($reserved > 0) {
                throw ValidationException::withMessages(['loan' => 'Ví đang xử lý khoản trả nợ trước đó. Hãy thử lại sau.']);
            }
            $borrower->vietcoin_debt_credit_id = null;
            $borrower->save();
        }
        $transfer = $this->wallet->transfer($lender, (string) Str::uuid(), VietcoinAccount::numberFor($borrower->id),
            $loan->amount, 'Cho vay Vietcoin · bàn '.(match ($room->game) {
                'poker' => 'Poker','phom' => 'Phỏm',default => 'Liêng'
            })." {$room->code}", purpose: 'loan');
        $loan->update(['status' => 'active', 'disbursement_id' => $transfer['transfer']->id]);
        $this->pending($room)->where('borrower_id', $borrower->id)->update(['status' => 'cancelled']);

        // A transfer never authorizes an ante. Require a fresh confirmation,
        // even if a previous hand's countdown has already expired.
        $members = $room->members;
        $index = $room->memberIndex($borrower->id);
        if ($index === null || ! isset($members[$index])) {
            throw new \LogicException('Missing borrower seat.');
        }
        $members[$index]['ready'] = false;
        if ($room->hand !== null) {
            $members[$index]['resumeLoan'] = $loan->id;
        }
        $room->members = $members;
        $room->save();

        return true;
    }

    public function cancelOffers(LiengRoom $room, ?int $member = null): void
    {
        $offers = LiengLoan::query()->where('room_id', $room->id)->whereIn('status', ['offered', 'requested']);
        if ($member !== null) {
            $offers->where(fn (Builder $query) => $query->where('borrower_id', $member)->orWhere('lender_id', $member));
        }
        $offers->update(['status' => 'cancelled']);
    }

    public function repay(User $user, string $id): void
    {
        $existing = LiengLoan::query()->whereKey($id)->where('borrower_id', $user->id)->firstOrFail();
        DB::transaction(function () use ($user, $existing): void {
            $parties = User::query()->whereKey([$user->id, $existing->lender_id])->orderBy('id')->lockForUpdate()->get();
            $loan = LiengLoan::query()->whereKey($existing->id)->lockForUpdate()->firstOrFail();
            if ($loan->status === 'repaid') {
                return;
            }
            abort_unless($loan->status === 'active', 409);
            if ($loan->lender_id === null || $parties->find($loan->lender_id) === null) {
                throw ValidationException::withMessages(['loan' => 'Tài khoản nhận khoản trả đã đóng.']);
            }
            $borrower = $parties->findOrFail($user->id);
            $plan = self::repaymentPlan($borrower, lock: true);
            if (! isset($plan[$loan->id]) && $borrower->vietcoin_balance - array_sum($plan) < $loan->amount) {
                throw ValidationException::withMessages(['loan' => 'Số dư khả dụng chưa đủ để trả khoản vay này.']);
            }
            $this->pay($borrower, $loan, $loan->lender_id);
        }, 3);
    }

    private function pay(User $borrower, LiengLoan $loan, int $lenderId): void
    {
        $transfer = $this->wallet->transfer($borrower, (string) Str::uuid(), VietcoinAccount::numberFor($lenderId),
            $loan->amount, "Trả khoản vay Vietcoin · bàn bài {$loan->room_code}", purpose: 'repayment');
        $loan->update(['status' => 'repaid', 'repayment_id' => $transfer['transfer']->id]);
    }

    /** @return Builder<LiengLoan> */
    private static function eligible(User $user): Builder
    {
        // The loan itself is not income that can immediately repay it.
        return self::borrowed($user->id)->select('lieng_loans.*')
            ->join('vietcoin_entries as advance', function (JoinClause $join): void {
                $join->on('advance.transfer_id', '=', 'lieng_loans.disbursement_id')
                    ->on('advance.user_id', '=', 'lieng_loans.borrower_id');
            })
            ->where('advance.id', '<', $user->vietcoin_debt_credit_id ?? 0)
            ->orderBy('advance.id');
    }

    public static function reservedForRepayment(User $wallet, bool $lock = false): int
    {
        return array_sum(self::repaymentPlan($wallet, $lock));
    }

    /** @return array<string, int> Full installments in disbursement order, keyed by loan ID. */
    private static function repaymentPlan(User $wallet, bool $lock): array
    {
        if ($wallet->vietcoin_debt_credit_id === null) {
            return [];
        }
        $remaining = $wallet->vietcoin_balance;
        $eligible = self::eligible($wallet);
        $plan = [];
        foreach (($lock ? $eligible->lockForUpdate() : $eligible)->pluck('lieng_loans.amount', 'lieng_loans.id') as $id => $amount) {
            if ($amount <= $remaining) {
                $remaining -= $amount;
                $plan[$id] = $amount;
            }
        }

        return $plan;
    }

    public function collect(int $borrowerId): void
    {
        $user = User::query()->find($borrowerId);
        if ($user === null || $user->vietcoin_debt_credit_id === null) {
            return;
        }
        $ids = self::eligible($user)->pluck('lieng_loans.lender_id')->filter()->push($borrowerId)->all();
        DB::transaction(function () use ($user, $ids): void {
            $wallets = User::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            $borrower = $wallets->find($user->id);
            if ($borrower === null || $borrower->vietcoin_debt_credit_id !== $user->vietcoin_debt_credit_id) {
                return;
            }
            $retry = false;
            $capacity = $wallets->mapWithKeys(fn (User $wallet): array => [
                $wallet->id => Vietcoin::MAX_BALANCE - $wallet->vietcoin_balance,
            ])->all();
            foreach (self::repaymentPlan($borrower, lock: true) as $id => $amount) {
                $loan = self::borrowed($borrower->id)->lockForUpdate()->findOrFail($id);
                $lenderId = $loan->lender_id;
                if ($lenderId === null || ($capacity[$lenderId] ?? 0) < $amount) {
                    $retry = true;

                    continue;
                }
                $this->pay($borrower, $loan, $lenderId);
                $capacity[$lenderId] -= $amount;
            }
            if (! $retry) {
                $borrower->vietcoin_debt_credit_id = null;
                $borrower->save();
            }
        }, 3);
    }

    public function collectPending(): void
    {
        User::query()->select('id')->whereNotNull('vietcoin_debt_credit_id')
            ->eachById(fn (User $user) => $this->collect($user->id), count: 50);
    }

    /** @return list<array{id: string, amount: int, roomCode: string, name: string, borrowed: bool, payable: bool}> */
    public function outstanding(User $user): array
    {
        $loans = LiengLoan::query()->where('status', 'active')->whereNotNull('lender_id')
            ->where(fn (Builder $query) => $query->where('borrower_id', $user->id)->orWhere('lender_id', $user->id))
            ->latest()->get()->map(function (LiengLoan $loan) use ($user): array {
                $borrowed = $loan->borrower_id === $user->id;

                return [
                    'id' => $loan->id, 'amount' => $loan->amount, 'roomCode' => $loan->room_code,
                    'name' => $borrowed ? $loan->lender_name : $loan->borrower_name,
                    'borrowed' => $borrowed, 'payable' => $borrowed && $loan->lender_id !== null,
                ];
            })->all();

        return array_values($loans);
    }
}

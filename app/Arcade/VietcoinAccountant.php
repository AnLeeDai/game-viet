<?php

namespace App\Arcade;

use App\Lieng\Loans;
use App\Models\User;
use App\Models\VietcoinEntry;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * @phpstan-import-type Party from VietcoinStatement
 *
 * @phpstan-type Report array{checkedAt: string, wallets: int, entries: int, total: int, findings: list<array{reason: string, userId: int, reference: ?string, difference: ?int}>} */
final class VietcoinAccountant
{
    use ManagesBotFunds;

    private const CACHE_KEY = 'vietcoin:audit:v2';

    /** @param Collection<int,User> $wallets */
    public static function verify($wallets): void
    {
        $balances = VietcoinEntry::query()->whereIn('user_id', $wallets->modelKeys())
            ->distinct('user_id')->orderBy('user_id')->latest('id')->pluck('balance_after', 'user_id');
        foreach ($wallets as $wallet) {
            if (isset($balances[$wallet->id]) && $balances[$wallet->id] !== $wallet->vietcoin_balance) {
                Log::warning('Vietcoin posting stopped: ledger mismatch', ['user_id' => $wallet->id]);
                throw ValidationException::withMessages(['amount' => 'Số dư không khớp sao kê. Giao dịch đã dừng để quản trị viên kiểm tra.']);
            }
        }
    }

    /** @param Party|null $counterparty */
    public static function post(User $wallet, string $key, string $kind, ?string $game, int $delta, ?string $transferId = null, bool $checkDebt = true, ?array $counterparty = null): void
    {
        $row = self::posting($wallet, $key, $kind, $game, $delta, $wallet->vietcoin_balance, $transferId, $counterparty);
        self::recordPostings($wallet, [$row], $checkDebt);
    }

    /**
     * @param  Party|null  $counterparty
     * @return array<string,mixed>
     */
    private static function posting(User $wallet, string $key, string $kind, ?string $game, int $delta, int $before, ?string $transferId, ?array $counterparty, bool $treasury = false): array
    {
        $balance = $before + $delta;
        $valid = match ($kind) {
            'opening' => $wallet->is_admin && $wallet->vietcoin_balance === 0 && $delta === Vietcoin::ADMIN_OPENING_BALANCE && $key === 'opening:admin',
            'welcome' => ! $wallet->is_admin && $wallet->vietcoin_balance === 0 && $delta === Vietcoin::OPENING_BALANCE && $key === 'welcome:'.$wallet->id,
            'transfer' => $transferId !== null && $key === 'transfer:'.$transferId.($delta > 0 ? ':in' : ':out'),
            'bot_grant','bot_return','bot_profit' => $treasury && $wallet->is_admin && isset($counterparty['botId'], GameBots::ROSTERS[$game][$counterparty['botId']])
                && (($kind === 'bot_grant') === ($delta < 0)) && str_starts_with($key, $kind.':') && str_ends_with($key, ':'.$counterparty['botId']),
            'hold' => $delta < 0 && isset(GameBots::ROSTERS[$game]),
            'refund', 'stake_return', 'win' => $delta > 0 && isset(GameBots::ROSTERS[$game]),
            'guest_win' => ! $wallet->is_admin && $delta === Vietcoin::GUEST_REWARD,
            'guest_reward' => $wallet->is_admin && $delta === -Vietcoin::GUEST_REWARD,
            default => false,
        };
        if (! $valid || $delta === 0 || $balance < 0 || $balance > Vietcoin::MAX_BALANCE
            || DB::transactionLevel() === 0 || ($kind === 'transfer') !== ($transferId !== null)) {
            throw new LogicException('Invalid Vietcoin posting.');
        }

        return [
            'user_id' => $wallet->id, 'event_key' => $key, 'kind' => $kind, 'game' => $game, 'transfer_id' => $transferId,
            'delta' => $delta, 'balance_after' => $balance,
            'counterparty' => $counterparty === null ? null : json_encode($counterparty, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ];
    }

    /** @param non-empty-list<array<string,mixed>> $rows */
    private static function recordPostings(User $wallet, array $rows, bool $checkDebt = true): void
    {
        // Validate and journal each leg but only update the wallet once per batch.
        if (VietcoinEntry::query()->insertOrIgnore($rows) !== count($rows)) {
            // A retry must be handled before posting any part of the transaction.
            throw new LogicException('Duplicate Vietcoin ledger entry.');
        }
        $last = $rows[array_key_last($rows)];
        $key = $last['event_key'];
        $balance = (int) $last['balance_after'];
        $delta = $balance - $wallet->vietcoin_balance;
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

    /** @return array{incoming: int, outgoing: int} */
    public static function totals(int $userId): array
    {
        $row = DB::table('vietcoin_entries')->where('user_id', $userId)
            ->selectRaw('sum(delta) FILTER (WHERE delta > 0) AS incoming, -sum(delta) FILTER (WHERE delta < 0) AS outgoing')->first();

        return ['incoming' => (int) $row->incoming, 'outgoing' => (int) $row->outgoing];
    }

    /** @return Report */
    public function latest(): array
    {
        return Cache::get(self::CACHE_KEY) ?? $this->audit();
    }

    /** @return Report */
    public function audit(): array
    {
        $row = DB::selectOne(File::get(database_path('queries/vietcoin-audit.sql')), [
            'legacy' => Vietcoin::LEGACY_OPENING_BALANCE,
            'maximum' => Vietcoin::MAX_BALANCE, 'welcome' => Vietcoin::OPENING_BALANCE,
        ]);
        $report = [
            'checkedAt' => now()->toIso8601String(), 'wallets' => (int) $row->wallets,
            'entries' => (int) $row->entries, 'total' => (int) $row->total,
            'findings' => json_decode($row->findings, true, flags: JSON_THROW_ON_ERROR),
        ];
        Cache::put(self::CACHE_KEY, $report, now()->addMinutes(6));
        if ($report['total'] > 0) {
            Log::warning('Vietcoin audit requires review', $report);
        }

        return $report;
    }
}

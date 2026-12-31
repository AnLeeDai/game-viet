<?php

namespace App\Arcade;

use App\Models\User;
use App\Models\VietcoinEntry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/** @phpstan-type Report array{checkedAt: string, wallets: int, entries: int, total: int, findings: list<array{reason: string, userId: int, reference: ?string, difference: ?int}>} */
final class VietcoinAccountant
{
    private const CACHE_KEY = 'vietcoin:audit:v1';

    /** Call after locking both accounts, before any money moves. */
    public static function verifyTransfer(User $sender, User $recipient): void
    {
        $balances = VietcoinEntry::query()->whereIn('user_id', [$sender->id, $recipient->id])
            ->distinct('user_id')->orderBy('user_id')->latest('id')->pluck('balance_after', 'user_id');
        foreach ([$sender, $recipient] as $wallet) {
            if (isset($balances[$wallet->id]) && $balances[$wallet->id] !== $wallet->vietcoin_balance) {
                Log::warning('Vietcoin transfer stopped: ledger mismatch', ['user_id' => $wallet->id]);
                throw ValidationException::withMessages(['amount' => 'Số dư không khớp sao kê. Giao dịch đã dừng để quản trị viên kiểm tra.']);
            }
        }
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

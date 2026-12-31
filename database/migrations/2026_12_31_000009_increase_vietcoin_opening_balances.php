<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE users ALTER COLUMN vietcoin_balance SET DEFAULT 10000000');
        DB::statement('CREATE INDEX vietcoin_wallet_history ON vietcoin_entries (user_id, id DESC)');
        DB::statement("CREATE UNIQUE INDEX vietcoin_one_opening ON vietcoin_entries (user_id) WHERE kind IN ('welcome', 'opening')");

        // PostgreSQL runs the entire migration in one transaction, including the ledger post.
        $admin = DB::table('users')->where('is_admin', true)->lockForUpdate()->first();
        $key = 'funding:admin:10b';
        if ($admin === null || $admin->vietcoin_balance >= 10_000_000_000 ||
            DB::table('vietcoin_entries')->where('event_key', $key)->exists()) {
            return;
        }

        DB::table('vietcoin_entries')->insert([
            'user_id' => $admin->id, 'event_key' => $key, 'kind' => 'funding',
            'delta' => 10_000_000_000 - $admin->vietcoin_balance, 'balance_after' => 10_000_000_000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('users')->where('id', $admin->id)->update(['vietcoin_balance' => 10_000_000_000, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Posted funds may have been spent already. Never reverse them on rollback.
        DB::statement('DROP INDEX vietcoin_one_opening');
        DB::statement('DROP INDEX vietcoin_wallet_history');
        DB::statement('ALTER TABLE users ALTER COLUMN vietcoin_balance SET DEFAULT 10000');
    }
};

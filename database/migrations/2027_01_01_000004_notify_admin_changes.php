<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // PostgreSQL delivers one notification for the whole committed transaction.
    // Exclude game frames, session activity and lease renewal.
    private const EVENTS = [
        'users' => 'INSERT OR DELETE OR UPDATE OF name, email, blocked_at, is_admin, vietcoin_balance, vietcoin_debt_credit_id',
        'vietcoin_accounts' => 'INSERT OR DELETE OR UPDATE',
        'vietcoin_entries' => 'INSERT OR DELETE OR UPDATE',
        'vietcoin_transfers' => 'INSERT OR DELETE OR UPDATE',
        'vietcoin_wagers' => 'INSERT OR DELETE OR UPDATE OF status, amount, winner_id',
        'lieng_wagers' => 'INSERT OR DELETE OR UPDATE OF status, reserved, payout, committed',
        'lieng_loans' => 'INSERT OR DELETE OR UPDATE',
        'bot_funds' => 'INSERT OR DELETE OR UPDATE',
        'bot_entries' => 'INSERT OR DELETE OR UPDATE',
        'bot_performances' => 'INSERT OR DELETE OR UPDATE',
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        CREATE OR REPLACE FUNCTION notify_gameviet_admin() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            PERFORM pg_notify('gameviet_admin', 'refresh');
            RETURN NULL;
        END $$;
        SQL);
        foreach (self::EVENTS as $table => $event) {
            DB::unprepared("CREATE TRIGGER admin_changed AFTER {$event} ON {$table} FOR EACH ROW EXECUTE FUNCTION notify_gameviet_admin()");
        }
    }

    public function down(): void
    {
        foreach (self::EVENTS as $table => $event) {
            DB::unprepared("DROP TRIGGER admin_changed ON {$table}");
        }
        DB::unprepared('DROP FUNCTION notify_gameviet_admin()');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lieng_rooms', fn (Blueprint $table) => $table->boolean('balanced')->default(false));
        Schema::create('bot_performances', function (Blueprint $table) {
            $table->string('bot_id', 32)->primary();
            $table->bigInteger('wins');
            $table->bigInteger('draws');
            $table->bigInteger('losses');
            $table->double('expected');
            $table->double('form');
        });

        // Old Liêng statements group five seats in one wallet, so they cannot be scored per bot.
        DB::statement(<<<'SQL'
            INSERT INTO bot_performances (bot_id, wins, draws, losses, expected, form)
            SELECT bot_id, count(*) FILTER (WHERE status = 'lost'),
                   count(*) FILTER (WHERE status = 'refunded'), count(*) FILTER (WHERE status = 'paid'),
                   count(*) * 0.5, avg(CASE status WHEN 'lost' THEN 0.5 WHEN 'paid' THEN -0.5 ELSE 0 END)
            FROM vietcoin_wagers
            WHERE bot_id IS NOT NULL AND status IN ('paid','lost','refunded')
            GROUP BY bot_id
            SQL);

        // Verify the final state at commit, including transactions posting several legs to one wallet.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION verify_vietcoin_wallet() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE wallet_id bigint;
            BEGIN
                IF TG_TABLE_NAME = 'users' THEN
                    wallet_id := NEW.id;
                ELSE
                    wallet_id := NEW.user_id;
                    IF EXISTS (
                        SELECT 1 FROM vietcoin_entries e WHERE e.user_id = wallet_id
                        AND e.id = (SELECT max(id) FROM vietcoin_entries WHERE user_id = wallet_id AND id < NEW.id)
                        AND e.balance_after + NEW.delta <> NEW.balance_after
                    ) THEN
                        RAISE EXCEPTION 'Invalid Vietcoin ledger transition' USING ERRCODE = '23514';
                    END IF;
                    IF NEW.kind = 'transfer' AND NOT EXISTS (
                        SELECT 1 FROM vietcoin_transfers t
                        JOIN vietcoin_entries debit ON debit.transfer_id = t.id AND debit.user_id = t.sender_id
                            AND debit.kind = 'transfer' AND debit.delta = -t.amount
                        JOIN vietcoin_entries credit ON credit.transfer_id = t.id AND credit.user_id = t.recipient_id
                            AND credit.kind = 'transfer' AND credit.delta = t.amount
                        WHERE t.id = NEW.transfer_id AND t.amount > 0 AND t.sender_id <> t.recipient_id
                            AND NEW.id IN (debit.id, credit.id)
                    ) THEN
                        RAISE EXCEPTION 'Unbalanced Vietcoin transfer' USING ERRCODE = '23514';
                    END IF;
                END IF;
                IF EXISTS (
                    SELECT 1 FROM users u WHERE u.id = wallet_id AND
                    (u.vietcoin_balance NOT BETWEEN 0 AND 9007199254740991 OR
                     u.vietcoin_balance IS DISTINCT FROM (
                         SELECT balance_after FROM vietcoin_entries
                         WHERE user_id = wallet_id ORDER BY id DESC LIMIT 1
                     ))
                ) THEN
                    RAISE EXCEPTION 'Vietcoin wallet does not match ledger' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END $$;
            CREATE CONSTRAINT TRIGGER vietcoin_wallet_guard AFTER INSERT OR UPDATE OF vietcoin_balance ON users
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION verify_vietcoin_wallet();
            CREATE CONSTRAINT TRIGGER vietcoin_entry_guard AFTER INSERT ON vietcoin_entries
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION verify_vietcoin_wallet();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER vietcoin_entry_guard ON vietcoin_entries; DROP TRIGGER vietcoin_wallet_guard ON users; DROP FUNCTION verify_vietcoin_wallet();');
        Schema::dropIfExists('bot_performances');
        Schema::table('lieng_rooms', fn (Blueprint $table) => $table->dropColumn('balanced'));
    }
};

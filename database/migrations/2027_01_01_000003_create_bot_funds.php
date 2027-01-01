<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['vietcoin_wagers', 'lieng_wagers'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->boolean('bot_funded')->default(false));
        }
        Schema::create('bot_funds', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('admin_id')->constrained('users')->restrictOnDelete();
            $t->bigInteger('player_id')->nullable();
            $t->bigInteger('room_id')->nullable();
            $t->string('game', 12);
            $t->string('bot_id', 32);
            $t->uuid('match_id')->index();
            $t->bigInteger('granted');
            $t->bigInteger('balance');
            $t->bigInteger('held');
            $t->boolean('collect_requested')->default(false);
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->unique(['match_id', 'bot_id']);
        });
        Schema::create('bot_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('fund_id')->constrained('bot_funds')->restrictOnDelete();
            $t->uuid('match_id')->index();
            $t->string('event_key', 96)->unique();
            $t->string('kind', 12);
            $t->bigInteger('delta');
            $t->bigInteger('held_delta');
            $t->bigInteger('balance_after');
            $t->bigInteger('held_after');
            $t->jsonb('counterparty')->nullable();
            $t->integer('limit_bps')->nullable();
            $t->bigInteger('credit_limit')->nullable();
            $t->timestamp('created_at');
            $t->index(['fund_id', 'id']);
        });
        DB::unprepared(<<<'SQL'
        -- A closed profile loses its operational wallet. Keep the accounting
        -- references for reconciliation without copying login or profile data.
        CREATE TABLE closed_wallet_entries AS
            SELECT id,user_id,event_key,kind,game,transfer_id,delta,balance_after,counterparty,created_at
            FROM vietcoin_entries WITH NO DATA;
        ALTER TABLE closed_wallet_entries ADD PRIMARY KEY (id);
        CREATE OR REPLACE FUNCTION preserve_closed_wallet() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            INSERT INTO closed_wallet_entries
                SELECT id,user_id,event_key,kind,game,transfer_id,delta,balance_after,counterparty,created_at
                FROM vietcoin_entries WHERE user_id=OLD.id;
            RETURN OLD;
        END $$;
        CREATE TRIGGER archive_wallet BEFORE DELETE ON users FOR EACH ROW EXECUTE FUNCTION preserve_closed_wallet();
        CREATE VIEW accounting_wallet_entries AS
            SELECT id,user_id,event_key,kind,game,transfer_id,delta,balance_after,counterparty,created_at FROM vietcoin_entries
            UNION ALL SELECT * FROM closed_wallet_entries;

        CREATE INDEX bot_open_funds ON bot_funds (admin_id, bot_id) WHERE closed_at IS NULL;
        CREATE INDEX bot_due_funds ON bot_funds (expires_at) WHERE closed_at IS NULL AND held = 0;
        ALTER TABLE bot_funds ADD CONSTRAINT valid_bot_fund CHECK (
            granted > 0 AND balance >= 0 AND held >= 0 AND (player_id IS NULL) <> (room_id IS NULL)
            AND (closed_at IS NULL OR (balance = 0 AND held = 0))
        );
        ALTER TABLE bot_entries ADD CONSTRAINT valid_bot_operation CHECK (
            balance_after >= 0 AND held_after >= 0 AND CASE kind
                WHEN 'bot_grant' THEN delta > 0 AND held_delta=0 AND credit_limit IS NOT NULL AND delta<=credit_limit AND limit_bps IS NOT NULL AND limit_bps IN (50,100,200,400)
                WHEN 'bot_return' THEN delta<0 AND held_delta=0
                WHEN 'bot_profit' THEN delta<0 AND held_delta=0
                WHEN 'lock' THEN delta<0 AND held_delta=-delta AND credit_limit IS NOT NULL AND held_after<=credit_limit AND limit_bps IS NOT NULL AND limit_bps IN (50,100,200,400)
                WHEN 'unlock' THEN delta>0 AND held_delta=-delta
                WHEN 'payment' THEN delta=0 AND held_delta<0 AND counterparty IS NOT NULL
                WHEN 'receipt' THEN delta>0 AND held_delta=0 AND counterparty IS NOT NULL
                ELSE false END
        );
        CREATE OR REPLACE FUNCTION check_bot_posting() RETURNS trigger LANGUAGE plpgsql AS $$
        DECLARE
            fid uuid;
            prior bot_entries%ROWTYPE;
        BEGIN
            IF TG_TABLE_NAME='vietcoin_entries' THEN
                IF NOT EXISTS (
                    SELECT 1 FROM bot_entries b JOIN bot_funds f ON f.id=b.fund_id
                    WHERE b.event_key=NEW.event_key AND b.delta=-NEW.delta AND b.kind=NEW.kind
                      AND f.game=NEW.game AND f.admin_id=NEW.user_id AND f.bot_id=NEW.counterparty->>'botId'
                ) THEN RAISE EXCEPTION 'Missing bot side of treasury entry' USING ERRCODE='23514'; END IF;
                RETURN NULL;
            ELSIF TG_TABLE_NAME='bot_entries' THEN
                fid:=NEW.fund_id;
                SELECT * INTO prior FROM bot_entries WHERE fund_id=fid AND id<NEW.id ORDER BY id DESC LIMIT 1;
                IF coalesce(prior.balance_after,0)+NEW.delta<>NEW.balance_after
                  OR coalesce(prior.held_after,0)+NEW.held_delta<>NEW.held_after THEN
                    RAISE EXCEPTION 'Broken bot ledger sequence' USING ERRCODE='23514';
                END IF;
                IF NEW.kind IN ('bot_grant','bot_return','bot_profit') AND NOT EXISTS (
                    SELECT 1 FROM vietcoin_entries e JOIN bot_funds f ON f.id=fid
                    WHERE e.event_key=NEW.event_key AND e.kind=NEW.kind AND e.delta=-NEW.delta
                      AND e.user_id=f.admin_id AND e.game=f.game AND e.counterparty->>'botId'=f.bot_id
                ) THEN RAISE EXCEPTION 'Missing treasury side of bot entry' USING ERRCODE='23514'; END IF;
            ELSE
                fid:=NEW.id;
                IF TG_OP='INSERT' OR NEW.granted<>OLD.granted THEN
                    IF (SELECT granted FROM bot_funds WHERE id=fid) IS DISTINCT FROM
                        (SELECT sum(delta) FROM bot_entries WHERE fund_id=fid AND kind='bot_grant')
                    THEN RAISE EXCEPTION 'Bot principal does not match grants' USING ERRCODE='23514'; END IF;
                END IF;
            END IF;
            IF NOT EXISTS (
                SELECT 1 FROM bot_funds f JOIN LATERAL
                  (SELECT * FROM bot_entries WHERE fund_id=f.id ORDER BY id DESC LIMIT 1) e ON true
                WHERE f.id=fid AND f.balance=e.balance_after AND f.held=e.held_after AND f.match_id=e.match_id
            ) THEN RAISE EXCEPTION 'Bot balance does not match journal' USING ERRCODE='23514'; END IF;
            RETURN NULL;
        END $$;
        CREATE OR REPLACE FUNCTION prevent_bot_entry_change() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            RAISE EXCEPTION 'Cannot change a posted bot entry' USING ERRCODE='23514';
        END $$;
        CREATE TRIGGER bot_immutable BEFORE UPDATE OR DELETE ON bot_entries FOR EACH ROW EXECUTE FUNCTION prevent_bot_entry_change();
        CREATE TRIGGER treasury_immutable BEFORE UPDATE OR DELETE ON vietcoin_entries
            FOR EACH ROW WHEN (OLD.kind IN ('bot_grant','bot_return','bot_profit')) EXECUTE FUNCTION prevent_bot_entry_change();
        CREATE CONSTRAINT TRIGGER bot_fund_check AFTER INSERT OR UPDATE ON bot_funds
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_bot_posting();
        CREATE CONSTRAINT TRIGGER bot_entry_check AFTER INSERT ON bot_entries
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_bot_posting();
        CREATE CONSTRAINT TRIGGER treasury_entry_check AFTER INSERT ON vietcoin_entries
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.kind IN ('bot_grant','bot_return','bot_profit')) EXECUTE FUNCTION check_bot_posting();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
        DROP TRIGGER archive_wallet ON users;
        DROP FUNCTION preserve_closed_wallet();
        DROP VIEW accounting_wallet_entries;
        DROP TABLE closed_wallet_entries;
        DROP TRIGGER treasury_entry_check ON vietcoin_entries;
        DROP TRIGGER treasury_immutable ON vietcoin_entries;
        DROP TABLE bot_entries;
        DROP TABLE bot_funds;
        DROP FUNCTION check_bot_posting();
        DROP FUNCTION prevent_bot_entry_change();
        SQL);
        foreach (['vietcoin_wagers', 'lieng_wagers'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('bot_funded'));
        }
    }
};

<?php

namespace App\Arcade;

use App\Lieng\Hand;
use App\Lieng\Loans;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * @phpstan-import-type Party from VietcoinStatement
 *
 * @phpstan-type Leg array{amount:int,party:Party}
 * @phpstan-type Flow array{out:list<Leg>,in:list<Leg>}
 * @phpstan-type Journal list<array<string,mixed>>
 */
trait ManagesBotFunds
{
    public const TABLE_STAKES = 5;

    /**
     * Reserve a different identity for each seat that cannot afford the next ante.
     * Only public seat IDs and the accountant's funds enter this decision.
     *
     * @param  list<string>  $preferred
     * @return list<string>
     */
    public static function lineup(string $game, ?string $previous, int $stake, array $preferred): array
    {
        if (! $previous || ! $stake || ! $preferred) {
            return $preferred;
        }
        $funds = DB::table('bot_funds')->where('match_id', $previous)->where('game', $game)
            ->whereNull('closed_at')->get(['bot_id', 'balance', 'held'])->keyBy('bot_id');
        $bench = array_values(array_diff(array_keys(GameBots::ROSTERS[$game]), $preferred, $funds->keys()->all()));
        shuffle($bench);
        foreach ($preferred as $i => $id) {
            $fund = $funds->get($id);
            if ($fund && $fund->balance + $fund->held < $stake) {
                $preferred[$i] = array_pop($bench) ?? throw new LogicException('Missing substitute bot.');
            }
        }

        return $preferred;
    }

    /**
     * @param  list<string>  $priorSeats
     * @return list<array{id: null, name: string, bot: true, botId: string}>
     */
    public static function cardSeats(int $count, string $game, int $stake, ?string $previous, array $priorSeats): array
    {
        $seats = GameBots::liengSeats($count, $game, $priorSeats);
        $ids = self::lineup($game, $previous, $stake, array_column($seats, 'botId'));

        return GameBots::liengSeats($count, $game, $ids);
    }

    public static function duelSeat(string $game, string $match, int $stake, ?string $previous, ?string $incumbent): ?string
    {
        if ($stake <= 0) {
            return null;
        }
        if ($previous === null || $incumbent === null) {
            return GameBots::opponent($game, $match)['id'];
        }

        return self::lineup($game, $previous, $stake, [$incumbent])[0];
    }

    public static function rate(string $level): int
    {
        return match ($level) {
            'Cần cải thiện' => 50,
            'Đang đánh giá','Ổn định' => 100,
            'Giỏi' => 200,
            'Cao thủ' => 400,
            default => throw new LogicException('Unknown bot level')
        };
    }

    public static function limit(int $capital, int $bps): int
    {
        return intdiv(max(0, $capital) * $bps, 10000);
    }

    /** @param list<int> $players */
    public static function sponsor(array $players): int
    {
        $id = User::query()->where('is_admin', true)->whereNull('blocked_at')->orderBy('id')->value('id');
        if ($id === null || in_array($id, $players, true)) {
            throw ValidationException::withMessages(['stake' => $id === null ? 'Quỹ máy chưa sẵn sàng. Hãy chọn mức cược 0.' : 'Ví cấp vốn không thể tham gia bàn có máy.']);
        }

        return $id;
    }

    /**
     * Only recoverable principal counts as capital. Profits belong to the
     * session until collection. Reinvested profit also consumes the risk limit.
     *
     * @return array{capital:int,exposure:array<string,int>,profit:array<string,int>,loss:array<string,int>,liquid:array<string,int>,held:array<string,int>}
     */
    public static function funding(User $admin, bool $lock = false): array
    {
        $capital = max(0, $admin->vietcoin_balance - Loans::reservedForRepayment($admin, $lock));
        $exposure = $profit = $loss = $liquid = $held = [];
        // Split each table before summing. A winning table must not hide
        // the same bot's loss elsewhere. Stakes still in play remain assets.
        $rows = DB::table('bot_funds')->where('admin_id', $admin->id)->whereNull('closed_at')->groupBy('bot_id')
            ->selectRaw('bot_id, sum(least(granted,balance+held)) as principal, sum(greatest(held,least(granted,balance+held))) as exposure,
                sum(greatest(balance+held-granted,0)) as profit, sum(greatest(granted-balance-held,0)) as loss,
                sum(balance) as liquid, sum(held) as held')->get();
        foreach ($rows as $row) {
            $capital += (int) $row->principal;
            $exposure[$row->bot_id] = (int) $row->exposure;
            $profit[$row->bot_id] = (int) $row->profit;
            $loss[$row->bot_id] = (int) $row->loss;
            $liquid[$row->bot_id] = (int) $row->liquid;
            $held[$row->bot_id] = (int) $row->held;
        }

        return compact('capital', 'exposure', 'profit', 'loss', 'liquid', 'held');
    }

    /**
     * The caller locks the sponsor together with player wallets by ascending
     * user ID. That lock serializes the aggregate limit check across all tables.
     *
     * @param  list<string>  $bots
     * @return array<string, int> Actual escrow by seat, including the ante.
     */
    public static function allocate(User $admin, string $game, string $match, array $bots, int $amount, ?int $player, ?int $room, ?string $previous, bool $walletTable = false): array
    {
        if (! $admin->is_admin || $admin->blocked_at !== null || $amount <= 0 || ! $bots || count(array_unique($bots)) !== count($bots)
            || ($room === null) === ($player === null) || DB::transactionLevel() === 0) {
            throw new LogicException('Invalid bot funding request.');
        }
        $old = $previous === null ? [] : DB::table('bot_funds')->where('match_id', $previous)->where('game', $game)
            ->where('admin_id', $admin->id)->where('player_id', $player)->where('room_id', $room)->whereNull('closed_at')
            ->orderBy('bot_id')->lockForUpdate()->get()->keyBy('bot_id')->all();
        $funding = self::funding($admin, true);
        $profiles = DB::table('bot_performances')->whereIn('bot_id', $bots)->get()->keyBy('bot_id');
        $funds = $entries = $stacks = [];
        $available = $admin->vietcoin_balance - Loans::reservedForRepayment($admin, true);
        $initial = self::TABLE_STAKES * $amount;
        $needed = 0;
        foreach ($bots as $bot) {
            if (! isset(GameBots::ROSTERS[$game][$bot])) {
                throw new LogicException('Invalid bot identity.');
            }
            $fund = $old[$bot] ?? (object) [
                'id' => (string) Str::uuid(), 'admin_id' => $admin->id, 'game' => $game, 'bot_id' => $bot,
                'player_id' => $player, 'room_id' => $room, 'granted' => 0, 'held' => 0, 'balance' => 0,
                'closed_at' => null, 'collect_requested' => false, 'created_at' => now(),
            ];
            if ($fund->held !== 0 || $fund->collect_requested) {
                throw new LogicException('Unsettled bot funds cannot be reused.');
            }
            $bps = self::rate(BotPerformance::summary($profiles->get($bot))['level']);
            $limit = self::limit($funding['capital'], $bps);
            $base = min((int) $fund->granted, (int) $fund->balance);
            $other = ($funding['exposure'][$bot] ?? 0) - $base;
            $grant = isset($old[$bot]) ? 0 : $initial;
            $cash = (int) $fund->balance + $grant;
            $headroom = $limit - $other;
            if ($cash < $amount || max($amount, $base, $grant) > $headroom) {
                throw ValidationException::withMessages(['stake' => GameBots::ROSTERS[$game][$bot].' không đủ hạn mức cho bàn này. Hãy giảm cọc hoặc chọn bàn khác.']);
            }
            $fund->match_id = $match;
            $fund->expires_at = null;
            if ($grant > 0) {
                $needed += $grant;
                $fund->granted = $grant;
                self::moveBot($fund, $entries, 'bot_grant', $grant, 0, limit: $headroom, bps: $bps);
            }
            // Only the playable portion is in escrow. Spare cash belongs to this table.
            $maximum = match ($game) {
                'lieng' => $walletTable ? $cash : Hand::BALANCED_STAKE_MULTIPLIER * $amount,
                default => $amount,
            };
            $stack = min($cash, $headroom, $maximum);
            $stacks[$bot] = $stack;
            self::moveBot($fund, $entries, 'lock', -$stack, $stack, limit: $headroom, bps: $bps);
            $funds[] = $fund;
        }
        if ($needed > $available) {
            throw ValidationException::withMessages(['stake' => 'Quỹ cấp vốn không đủ Vietcoin. Hãy giảm cọc hoặc số máy.']);
        }
        self::writeFunds($funds, $entries, $admin);

        return $stacks;
    }

    /**
     * A payment consumes escrow, never the sponsor's balance. Return the unused
     * portion and each receipt to this bot's private table account.
     *
     * @param  array<string,Flow>  $flows
     */
    public static function settleBots(string $match, array $flows, bool $cancel = false): int
    {
        $funds = DB::table('bot_funds')->where('match_id', $match)->whereNull('closed_at')->orderBy('bot_id')->lockForUpdate()->get()->all();
        if (! $funds || (! $cancel && count($funds) !== count($flows))) {
            throw new LogicException('Missing funded bot seats.');
        }
        $entries = [];
        $net = 0;
        $collect = $cancel;
        foreach ($funds as $fund) {
            $bot = $fund->bot_id;
            if (($fund->held <= 0 && $fund->game !== 'phom') || (! $cancel && ! isset($flows[$bot]))) {
                throw new LogicException('Invalid bot settlement.');
            }
            foreach ($flows[$bot]['out'] ?? [] as $leg) {
                $net -= $leg['amount'];
                self::moveBot($fund, $entries, 'payment', 0, -$leg['amount'], $leg['party']);
            }
            if ($fund->held > 0) {
                $unused = (int) $fund->held;
                self::moveBot($fund, $entries, 'unlock', $unused, -$unused);
            }
            foreach ($flows[$bot]['in'] ?? [] as $leg) {
                $net += $leg['amount'];
                self::moveBot($fund, $entries, 'receipt', $leg['amount'], 0, $leg['party']);
            }
            $fund->expires_at = now()->addMinutes(5);
            $collect = $collect || $fund->collect_requested;
        }
        self::writeFunds(array_values($funds), $entries);
        if ($collect) {
            self::collectBots($match);
        }

        return $net;
    }

    /**
     * An active pot must settle first. A stale exit only sees the match it
     * actually left, even if its account has since been reused by a new hand.
     *
     * @param  list<string>|null  $keep
     */
    public static function collectBots(string $match, ?array $keep = null, ?int $stake = null): void
    {
        DB::transaction(function () use ($match, $keep, $stake) {
            $funds = DB::table('bot_funds')->where('match_id', $match)->whereNull('closed_at')->where(function ($q) use ($keep, $stake) {
                $q->whereNotIn('bot_id', $keep ?? [])->orWhere('expires_at', '<=', now());
                if ($stake !== null) {
                    $q->orWhere('granted', '<>', self::TABLE_STAKES * $stake);
                }
            })
                ->orderBy('bot_id')->lockForUpdate()->get()->all();
            if (! $funds) {
                return;
            }
            if (array_any($funds, fn ($f) => $f->held > 0)
                || ($funds[0]->game === 'phom' && DB::table('lieng_wagers')->where('match_id', $match)->where('status', 'held')->exists())) {
                DB::table('bot_funds')->whereIn('id', array_column($funds, 'id'))->update(['collect_requested' => true]);

                return;
            }
            $wallets = User::query()->whereKey($funds[0]->admin_id)->lockForUpdate()->get();
            self::verify($wallets);
            $admin = $wallets->sole();
            $entries = [];
            foreach ($funds as $fund) {
                if ($fund->admin_id !== $admin->id) {
                    throw new LogicException('Mixed sponsors.');
                }
                $principal = min((int) $fund->balance, (int) $fund->granted);
                if ($principal > 0) {
                    self::moveBot($fund, $entries, 'bot_return', -$principal, 0);
                }
                if ($fund->balance > 0) {
                    self::moveBot($fund, $entries, 'bot_profit', -(int) $fund->balance, 0);
                }
                $fund->closed_at = now();
                $fund->expires_at = null;
            }
            self::writeFunds(array_values($funds), $entries, $admin);
        }, 3);
    }

    /**
     * A running Phỏm hand can only spend its own prefunded table balance.
     *
     * @param  Party  $from
     * @param  Party  $to
     */
    public static function payPhomBots(string $match, int $sequence, array $from, array $to, int $amount, User $admin): int
    {
        $botIds = array_values(array_filter([$from['botId'] ?? null, $to['botId'] ?? null]));
        $funds = DB::table('bot_funds')->where('game', 'phom')->where('match_id', $match)
            ->where('admin_id', $admin->id)->whereIn('bot_id', $botIds)->whereNull('closed_at')
            ->orderBy('bot_id')->lockForUpdate()->get()->keyBy('bot_id')->all();
        if (! $admin->is_admin || count($funds) !== count($botIds) || ! $funds) {
            throw new LogicException('Missing Phỏm seat.');
        }
        $entries = [];
        $recipient = isset($to['botId']) ? $funds[$to['botId']] : null;
        if ($recipient !== null) {
            $amount = min($amount, Vietcoin::MAX_BALANCE - (int) $recipient->balance - (int) $recipient->held);
        }
        if (isset($from['botId'])) {
            $fund = $funds[$from['botId']];
            if ($amount > $fund->held) {
                $funding = self::funding($admin, true);
                $profile = DB::table('bot_performances')->where('bot_id', $fund->bot_id)->first();
                $bps = self::rate(BotPerformance::summary($profile)['level']);
                $principal = min($fund->granted, $fund->held + $fund->balance);
                $other = $funding['exposure'][$fund->bot_id] - max((int) $fund->held, (int) $principal);
                $limit = max((int) $fund->held, self::limit($funding['capital'], $bps) - $other);
                $amount = min($amount, $limit, (int) $fund->balance + (int) $fund->held);
                $lock = $amount - $fund->held;
                if ($lock > 0) {
                    self::moveBot($fund, $entries, 'lock', -$lock, $lock, limit: $limit, bps: $bps, sequence: $sequence);
                }
            }
            if ($amount > 0) {
                self::moveBot($fund, $entries, 'payment', 0, -$amount, $to, sequence: $sequence);
            }
        }
        if ($amount > 0 && $recipient !== null) {
            self::moveBot($recipient, $entries, 'receipt', $amount, 0, $from, sequence: $sequence);
        }
        if ($entries) {
            self::writeFunds(array_values($funds), $entries);
        }

        return $amount;
    }

    public static function collectExpired(): void
    {
        $ids = DB::table('bot_funds')->whereNull('closed_at')->where('held', 0)->where('expires_at', '<=', now())
            ->distinct()->limit(100)->pluck('match_id');
        foreach ($ids as $id) {
            self::collectBots($id);
        }
    }

    /**
     * @param  Journal  $entries
     * @param  Party|null  $party
     */
    private static function moveBot(stdClass $fund, array &$entries, string $kind, int $delta, int $locked, ?array $party = null, ?int $limit = null, ?int $bps = null, ?int $sequence = null): void
    {
        $fund->balance += $delta;
        $fund->held += $locked;
        if ($fund->balance < 0 || $fund->held < 0 || $fund->balance + $fund->held > Vietcoin::MAX_BALANCE || ($delta === 0 && $locked === 0)) {
            throw new LogicException('Invalid bot balance.');
        }
        $suffix = $party === null ? '' : ':'.($party['botId'] ?? $party['userId']);
        $entries[] = [
            'fund_id' => $fund->id, 'match_id' => $fund->match_id, 'kind' => $kind,
            'event_key' => "{$kind}:{$fund->match_id}:".($sequence === null ? '' : $sequence.':').$fund->bot_id.$suffix,
            'delta' => $delta, 'held_delta' => $locked, 'balance_after' => $fund->balance, 'held_after' => $fund->held,
            'counterparty' => $party === null ? null : json_encode($party, JSON_THROW_ON_ERROR),
            'limit_bps' => $bps, 'credit_limit' => $limit, 'created_at' => now(),
        ];
    }

    /**
     * @param  list<stdClass>  $funds
     * @param  Journal  $entries
     */
    private static function writeFunds(array $funds, array $entries, ?User $admin = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Missing accounting transaction.');
        }
        $rows = [];
        $byId = [];
        foreach ($funds as $fund) {
            $fund->updated_at = now();
            $rows[] = (array) $fund;
            $byId[$fund->id] = $fund;
        }
        DB::table('bot_funds')->upsert($rows, ['id'], ['match_id', 'granted', 'balance', 'held', 'updated_at', 'expires_at', 'closed_at']);
        if (! $entries) {
            return;
        }
        DB::table('bot_entries')->insert($entries);
        $postings = [];
        $balance = $admin->vietcoin_balance ?? 0;
        foreach ($entries as $entry) {
            if (! in_array($entry['kind'], ['bot_grant', 'bot_return', 'bot_profit'], true)) {
                continue;
            }
            $fund = $byId[$entry['fund_id']];
            if (! $admin || $admin->id !== $fund->admin_id) {
                throw new LogicException('Invalid treasury wallet.');
            }
            $party = VietcoinStatement::party(GameBots::label($fund->game, $fund->bot_id), null, null, $fund->bot_id);
            $delta = -(int) $entry['delta'];
            $postings[] = self::posting($admin, $entry['event_key'], $entry['kind'], $fund->game, $delta, $balance, null, $party, treasury: true);
            $balance += $delta;
        }
        if ($postings && $admin !== null) {
            self::recordPostings($admin, $postings);
        }
    }
}

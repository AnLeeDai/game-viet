<?php

namespace App\Http\Controllers;

use App\Arcade\BotPerformance;
use App\Arcade\GameBots;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Arcade\VietcoinStatement;
use App\Lieng\Loans;
use App\Models\LiengLoan;
use App\Models\LiengWager;
use App\Models\User;
use App\Models\VietcoinAccount;
use App\Models\VietcoinWager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class AdminController extends Controller
{
    public function index(Request $request): Response
    {
        return DB::transaction(function () use ($request): Response {
            // Use one snapshot for both sides of a grant, win or transfer.
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            return $this->dashboard($request);
        });
    }

    private function dashboard(Request $request): Response
    {
        $admin = $request->user()?->refresh();
        abort_if($admin === null, 401);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,blocked'],
        ]);
        $search = $filters['q'] ?? '';
        $status = $filters['status'] ?? '';
        $players = User::query()->where('is_admin', false);
        $counts = DB::table('users')->where('is_admin', false)->selectRaw('count(*) AS total, count(blocked_at) AS blocked')->first();
        $page = $players->join('vietcoin_accounts', 'users.id', '=', 'vietcoin_accounts.user_id')
            ->select(['users.id', 'users.name', 'users.email', 'users.blocked_at', 'users.vietcoin_balance', 'vietcoin_accounts.number'])
            ->selectSub(LiengLoan::query()->selectRaw('coalesce(sum(amount), 0)')
                ->whereColumn('borrower_id', 'users.id')->whereNotNull('lender_id')->where('status', 'active'), 'debt')
            ->when($status === 'active', fn (Builder $query) => $query->whereNull('blocked_at'))
            ->when($status === 'blocked', fn (Builder $query) => $query->whereNotNull('blocked_at'))
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $q) use ($search) {
                $pattern = '%'.addcslashes($search, '\\%_').'%';
                $q->whereLike('users.name', $pattern)->orWhereLike('users.email', $pattern)
                    ->orWhereLike('vietcoin_accounts.number', $pattern)
                    ->orWhereRaw('cast(users.id as text) = ?', [ltrim($search, '#')]);
            }))->orderByDesc('users.id')->paginate(15)->withQueryString();

        return Inertia::render('admin', [
            'audit' => app(VietcoinAccountant::class)->report(),
            'vietcoinBalance' => app(Vietcoin::class)->available($admin),
            'account' => VietcoinStatement::party($admin->name, $admin->id, VietcoinAccount::numberFor($admin->id)),
            'maxTransfer' => Vietcoin::MAX_BALANCE,
            'transferBlocked' => Loans::hasDebt($admin->id),
            'csrfToken' => $request->session()->token(),
            'stats' => ['totals' => VietcoinAccountant::totals($admin->id), 'total' => (int) $counts->total, 'blocked' => (int) $counts->blocked, ...$this->botFunding($admin)],
            'filters' => ['q' => $search, 'status' => $status],
            'players' => $page->getCollection()->map(fn (User $user): array => [
                'userId' => $user->id, 'name' => $user->name, 'email' => $user->email,
                'accountNumber' => $user->getAttribute('number'), 'balance' => $user->vietcoin_balance,
                'debt' => (int) $user->getAttribute('debt'), 'blocked' => $user->blocked_at !== null,
            ]),
            'pagination' => [
                'previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(),
                'current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total(),
            ],
        ]);
    }

    /** @return array<string,mixed> */
    private function botFunding(User $admin): array
    {
        $adminId = $admin->id;
        $funding = VietcoinAccountant::funding($admin);
        $amounts = $funding['held'];
        $reserved = array_sum($amounts);
        // Pre-migration bets sit directly in the original admin escrow.
        // They are distinct from a live bot's cash, exposure and locked amount.
        $legacy = VietcoinWager::query()->where('second_user_id', $adminId)->where('bot_funded', false)
            ->whereNotNull('expires_at')->where('status', 'held')
            ->selectRaw('id as match_id,game,amount as reserved,expires_at')
            ->toBase()->unionAll(LiengWager::query()->from('lieng_wagers as w')
            ->where('w.user_id', $adminId)->where('w.status', 'held')->where('w.bot_funded', false)
            ->where('w.bot_count', '>', 0)
            ->selectRaw("w.match_id,w.game,w.reserved,coalesce((select min(p.expires_at) from lieng_wagers p
                    where p.match_id=w.match_id and p.bot_count=0 and p.status='held'),w.expires_at) as expires_at")->toBase())
            ->orderBy('expires_at')->get();
        $legacyHolds = $legacy->map(fn ($row) => [
            'id' => $row->match_id, 'game' => $row->game, 'reserved' => (int) $row->reserved,
            'expiresAt' => $row->expires_at === null ? null : Carbon::parse($row->expires_at)->toIso8601String(),
        ]);
        // On closure the accountant returns principal and profit separately.
        // Use only the bot side of these paired entries. Grants are positive,
        // repayments negative, and unreturned principal is the final loss.
        $closed = DB::table('bot_funds as f')->join('bot_entries as e', 'e.fund_id', '=', 'f.id')
            ->where('f.admin_id', $adminId)->whereNotNull('f.closed_at')
            ->whereIn('e.kind', ['bot_grant', 'bot_return', 'bot_profit'])
            ->selectRaw("f.bot_id, -sum(e.delta) filter (where e.kind='bot_profit') as profit,
                sum(e.delta) filter (where e.kind in ('bot_grant','bot_return')) as loss")
            ->groupBy('f.bot_id')->get()->keyBy('bot_id');
        $history = DB::table('bot_performances')->get()->keyBy('bot_id');
        $bots = [];
        foreach (GameBots::ROSTERS as $game => $roster) {
            foreach ($roster as $id => $name) {
                $performance = BotPerformance::summary($history->get($id));
                $bps = VietcoinAccountant::rate($performance['level']);
                $bots[] = ['id' => $id, 'name' => $name, 'game' => $game, 'reserved' => $amounts[$id] ?? 0,
                    'cash' => $funding['liquid'][$id] ?? 0,
                    'openProfit' => $funding['profit'][$id] ?? 0, 'openLoss' => $funding['loss'][$id] ?? 0,
                    'profit' => (int) ($closed[$id]->profit ?? 0), 'loss' => (int) ($closed[$id]->loss ?? 0),
                    'exposure' => $funding['exposure'][$id] ?? 0, 'bps' => $bps,
                    'limit' => VietcoinAccountant::limit($funding['capital'], $bps), 'performance' => $performance];
            }
        }

        return [
            'capital' => $funding['capital'], 'botCash' => array_sum($funding['liquid']), 'reserved' => $reserved,
            'openProfit' => array_sum($funding['profit']), 'openLoss' => array_sum($funding['loss']),
            'profit' => (int) $closed->sum('profit'), 'loss' => (int) $closed->sum('loss'),
            'legacyReserved' => (int) $legacy->sum('reserved'), 'legacyHolds' => $legacyHolds, 'bots' => $bots,
        ];
    }

    public function journal(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'book' => ['nullable', 'in:wallet,bot'],
            'game' => ['nullable', 'in:'.implode(',', array_keys(GameBots::ROSTERS))],
            'kind' => ['nullable', 'string', 'max:20'],
        ]);
        $wallet = DB::table('accounting_wallet_entries as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('vietcoin_accounts as a', 'a.user_id', '=', 'u.id')
            ->leftJoin('vietcoin_transfers as t', 't.id', '=', 'e.transfer_id')
            ->leftJoin('lieng_loans as issued', 'issued.disbursement_id', '=', 'e.transfer_id')
            ->leftJoin('lieng_loans as repaid', 'repaid.repayment_id', '=', 'e.transfer_id')
            ->selectRaw(<<<'SQL'
                e.id, 'wallet' AS book, e.created_at, e.game,
                CASE WHEN issued.id IS NOT NULL THEN 'loan' WHEN repaid.id IS NOT NULL THEN 'repayment' ELSE e.kind END AS kind,e.event_key,
                coalesce(u.name,'Tài khoản đã đóng') AS owner, e.user_id,a.number AS account,
                e.delta,e.balance_after,0::bigint AS held_delta,0::bigint AS held_after,
                e.counterparty->>'botId' AS bot_id,
                CASE WHEN e.transfer_id IS NULL THEN coalesce(e.counterparty->>'name',
                    CASE WHEN e.kind IN ('hold','stake_return','refund') THEN 'Quỹ cược'
                         WHEN e.kind='win' THEN 'Quyết toán cũ' ELSE 'Game Việt' END)
                    WHEN e.delta>0 THEN t.sender_name ELSE t.recipient_name END AS party,
                CASE WHEN e.transfer_id IS NULL THEN coalesce(e.counterparty->>'botId',e.counterparty->>'userId')
                    WHEN e.delta>0 THEN t.sender_id::text ELSE t.recipient_id::text END AS party_id,
                CASE WHEN e.transfer_id IS NULL THEN e.counterparty->>'accountNumber'
                    WHEN e.delta>0 THEN t.sender_account ELSE t.recipient_account END AS party_account,
                t.note AS note, null::uuid AS fund_id,null::bigint AS credit_limit,null::integer AS limit_bps, null::bigint AS room_id,null::bigint AS player_id,coalesce(issued.id,repaid.id) AS loan_id
            SQL);
        $bot = DB::table('bot_entries as b')->join('bot_funds as f', 'f.id', '=', 'b.fund_id')
            ->selectRaw(<<<'SQL'
                b.id, 'bot', b.created_at,f.game,b.kind,b.event_key,
                f.bot_id,null::bigint,null,b.delta,b.balance_after,b.held_delta,b.held_after,
                f.bot_id,coalesce(b.counterparty->>'name', CASE WHEN b.kind LIKE 'bot_%' THEN 'Ví quản trị' ELSE 'Quỹ cược' END),
                coalesce(b.counterparty->>'botId',b.counterparty->>'userId', CASE WHEN b.kind LIKE 'bot_%' THEN f.admin_id::text END),
                b.counterparty->>'accountNumber',null,f.id,b.credit_limit,b.limit_bps,f.room_id,f.player_id,null::uuid
            SQL);
        $query = DB::query()->fromSub($wallet->unionAll($bot), 'journal');
        foreach (['book', 'game', 'kind'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $search = trim($filters['q'] ?? '');
        $botNames = array_merge(...array_values(GameBots::ROSTERS));
        if (($filters['book'] ?? '') === 'bot' && isset($botNames[$search])) {
            // A reference in the other side's event key is not this bot's entry.
            $query->where('bot_id', $search);
        } elseif (preg_match('/^(VC|BOT)-([0-9]+)$/i', $search, $ref)) {
            $query->where('book', strtoupper($ref[1]) === 'BOT' ? 'bot' : 'wallet')->whereRaw('id::text = ?', [ltrim($ref[2], '0')]);
        } elseif ($search !== '') {
            $needle = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], preg_replace('/^(?:VC|BOT)-/i', '', $search) ?? $search);
            $matchingBots = array_keys(array_filter($botNames, fn ($name) => mb_stripos($name, $search) !== false));
            $query->where(function ($q) use ($needle, $matchingBots) {
                $q->whereRaw("concat_ws(' ',owner,account,bot_id,party,party_account,event_key,fund_id,note,loan_id) ILIKE ?", ["%{$needle}%"])
                    ->orWhereIn('bot_id', $matchingBots)
                    ->orWhereRaw('user_id::text=? OR party_id=? OR player_id::text=? OR id::text=?', [ltrim($needle, '#'), ltrim($needle, '#'), ltrim($needle, '#'), ltrim($needle, '0')]);
            });
        }
        $page = $query->orderByDesc('created_at')->orderBy('book')->orderByDesc('id')->simplePaginate(20)->withQueryString();

        return Inertia::render('admin-journal', [
            'entries' => $page->items(), 'filters' => $filters, 'botNames' => $botNames,
            'previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(), 'page' => $page->currentPage(),
        ]);
    }

    public function audit(VietcoinAccountant $accountant): RedirectResponse
    {
        $accountant->audit();

        return back();
    }

    public function access(Request $request, User $user): RedirectResponse
    {
        $blocked = $request->validate(['blocked' => ['required', 'boolean:strict']])['blocked'];

        DB::transaction(function () use ($user, $blocked): void {
            $player = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($player->is_admin, 403);
            if ($blocked === ($player->blocked_at !== null)) {
                return;
            }
            $player->blocked_at = $blocked ? now() : null;
            if ($blocked) {
                $player->setRememberToken(Str::random(60));
                DB::table('sessions')->where('user_id', $player->id)->delete();
            }
            $player->save();
        }, 3);

        return back();
    }
}

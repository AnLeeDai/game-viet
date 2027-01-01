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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class AdminController extends Controller
{
    public function index(Request $request): Response
    {
        $admin = $request->user();
        abort_if($admin === null, 401);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,blocked'],
        ]);
        $search = $filters['q'] ?? '';
        $status = $filters['status'] ?? '';
        $players = User::query()->where('is_admin', false);
        $total = (clone $players)->count();
        $blocked = (clone $players)->whereNotNull('blocked_at')->count();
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
            'audit' => fn () => app(VietcoinAccountant::class)->latest(),
            'account' => VietcoinStatement::party($admin->name, $admin->id, VietcoinAccount::numberFor($admin->id)),
            'maxTransfer' => Vietcoin::MAX_BALANCE,
            'transferBlocked' => Loans::hasDebt($admin->id),
            'csrfToken' => $request->session()->token(),
            'stats' => ['totals' => VietcoinAccountant::totals($admin->id), 'total' => $total, 'blocked' => $blocked, ...$this->botFunding($admin->id)],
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

    /** @return array{reserved: int, legacyReserved: int, bots: list<array{id: string, name: string, game: string, reserved: int, performance: array<string,int|float|string|null>}>} */
    private function botFunding(int $adminId): array
    {
        $amounts = [];
        $reserved = 0;
        $duels = VietcoinWager::query()->where('second_user_id', $adminId)
            ->whereNotNull('expires_at')->where('status', 'held')
            ->groupBy('bot_id')->selectRaw('bot_id, sum(amount) as held')->get();
        foreach ($duels as $duel) {
            $amount = (int) $duel->getAttribute('held');
            $reserved += $amount;
            if ($duel->bot_id !== null) {
                $amounts[$duel->bot_id] = $amount;
            }
        }
        $hands = LiengWager::query()->where('user_id', $adminId)->where('status', 'held')
            ->where('bot_count', '>', 0)->select(['bot_ids', 'bot_count', 'reserved'])->cursor();
        foreach ($hands as $hand) {
            $reserved += $hand->reserved;
            $ids = $hand->bot_ids ?? [];
            if (count($ids) !== $hand->bot_count) {
                continue;
            }
            foreach ($ids as $id) {
                $amounts[$id] = ($amounts[$id] ?? 0) + intdiv($hand->reserved, $hand->bot_count);
            }
        }
        $history = DB::table('bot_performances')->get()->keyBy('bot_id');
        $bots = [];
        foreach (GameBots::ROSTERS as $game => $roster) {
            foreach ($roster as $id => $name) {
                $bots[] = ['id' => $id, 'name' => $name, 'game' => $game, 'reserved' => $amounts[$id] ?? 0, 'performance' => BotPerformance::summary($history->get($id))];
            }
        }

        return ['reserved' => $reserved, 'legacyReserved' => $reserved - array_sum(array_column($bots, 'reserved')), 'bots' => $bots];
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

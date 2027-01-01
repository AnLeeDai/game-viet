<?php

namespace App\Http\Controllers;

use App\Arcade\GameBots;
use App\Arcade\Vietcoin;
use App\Lieng\Hand;
use App\Models\LiengWager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** @phpstan-import-type State from Hand */
final class LiengController extends Controller
{
    public function __construct(private readonly Vietcoin $wallet) {}

    public function show(Request $request): Response
    {
        $hand = $this->current($request);
        if ($hand !== null && $hand->usesWallet() && $hand->nextAt() === null) {
            DB::transaction(fn () => $this->closeSolo($hand, $request->user()?->id), 3);
        }
        $request->session()->forget(['lieng.hand', 'lieng.owner']);

        return Inertia::render('lieng', $this->view($request, null) + [
            'csrfToken' => $request->session()->token(),
            'endpoints' => [
                'start' => route('games.lieng.start', absolute: false),
                'act' => route('games.lieng.act', absolute: false),
                'next' => route('games.lieng.next', absolute: false),
                'leave' => route('games.lieng.leave', absolute: false),
            ],
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['computer'])],
            'stake' => Vietcoin::stakeRules(), 'balanced' => ['sometimes', 'boolean:strict'],
        ]);
        $stake = $data['stake'] ?? 0;
        $user = $request->user();
        if ($stake > 0 && $user === null) {
            throw ValidationException::withMessages(['stake' => 'Đăng nhập để đặt Vietcoin.']);
        }
        $previous = $this->current($request);

        return $this->deal($request, $stake, $previous, $data['balanced'] ?? true);
    }

    public function next(Request $request): JsonResponse
    {
        $data = $request->validate(self::revisionRules());
        $previous = $this->current($request);
        $nextAt = $previous?->nextAt();
        if ($previous === null || $previous->store()['id'] !== $data['id']
            || $previous->store()['version'] !== $data['version'] || $nextAt === null || $nextAt > now()->getTimestamp()) {
            return $this->conflict($request, $previous);
        }

        return $this->deal($request, $previous->store()['stake'], $previous, $previous->store()['balanced'] ?? false);
    }

    public function leave(Request $request): JsonResponse
    {
        $data = $request->validate(self::revisionRules());
        $hand = $this->current($request);
        if ($hand !== null) {
            $state = $hand->store();
            if ($state['id'] !== $data['id'] || $state['version'] !== $data['version'] || $hand->nextAt() === null) {
                return $this->conflict($request, $hand);
            }

            // The session lock also covers /next. A delayed deal for this hand
            // must not reserve a fresh stake after the player has left.
            $request->session()->forget(['lieng.hand', 'lieng.owner']);
        }

        return response()->json(null, 204);
    }

    private function deal(Request $request, int $stake, ?Hand $previous, bool $balanced): JsonResponse
    {
        $user = $request->user();
        $dealer = $previous === null ? 0 : ($previous->store()['dealer'] + 1) % Hand::MAX_SEATS;
        $players = [
            ['id' => $user?->id, 'name' => $user->name ?? 'Bạn', 'bot' => false],
            ...GameBots::liengSeats(Hand::MAX_SEATS - 1),
        ];
        $deal = function () use ($previous, $players, $stake, $dealer, $user, $balanced): Hand {
            $hand = Hand::deal($players, 'computer', $stake, $dealer, walletBetting: true, balanced: $balanced);
            if ($previous !== null) {
                $this->closeSolo($previous, $user?->id);
            }
            if ($user !== null && ! $this->wallet->holdLieng($hand, [$user->id])) {
                throw ValidationException::withMessages(['stake' => 'Số dư hiện không đủ mức cọc. Hãy chọn mức cọc thấp hơn.']);
            }
            if ($hand->nextAt() !== null) {
                $this->wallet->finishLieng($hand);
            }

            return $hand;
        };
        $hand = $stake > 0 || $previous?->usesWallet() ? DB::transaction($deal, 3) : $deal();
        $this->save($request, $hand);

        return response()->json($this->view($request, $hand));
    }

    private function closeSolo(Hand $hand, ?int $userId): void
    {
        if ($hand->store()['stake'] > 0 && $hand->nextAt() === null && $userId !== null
            && ($wager = $this->soloWager($hand->store()['id'], $userId, lock: true)) !== null) {
            $this->wallet->closeSoloLieng(new Hand($wager->solo_hand ?? $hand->store()));
        }
    }

    public function act(Request $request): JsonResponse
    {
        $data = $request->validate(self::moveRules(solo: true));
        $hand = $this->current($request);
        if ($hand === null || $data['id'] !== $hand->store()['id'] || $data['version'] !== $hand->store()['version']) {
            return $this->conflict($request, $hand);
        }

        $state = $hand->store();
        $action = $data['action'];
        $userId = $request->user()?->id;
        try {
            $act = function () use ($state, $action, $data, $userId): array {
                $wager = null;
                $frames = [];
                if ($state['stake'] > 0 && $userId !== null) {
                    $wager = $this->soloWager($state['id'], $userId, lock: true);
                    if ($wager === null || ($wager->solo_hand['version'] ?? $state['version']) !== $data['version']) {
                        return [null, []];
                    }
                }
                $hand = new Hand($wager->solo_hand ?? $state);
                if ($action === 'computer' && $hand->computerTurn()) {
                    // Only bots act in this batch. The human's locked balance is
                    // unchanged until settlement. Stop at their next decision.
                    $balances = $this->wallet->liengBalances($hand, lock: true);
                    $limit = ($data['batch'] ?? false) ? Hand::MAX_SEATS - 1 : 1;
                    for ($turn = 0; $turn < $limit && $hand->computerTurn(); $turn++) {
                        if ($turn > 0) {
                            $frames[] = $hand->view(0);
                        }
                        $hand->compute($balances);
                    }
                } else {
                    $this->wallet->playLieng($hand, 0, $action, $data['amount'] ?? null);
                }
                if ($hand->nextAt() !== null) {
                    $this->wallet->finishLieng($hand);
                } else {
                    $wager?->update(['solo_hand' => $hand->store()]);
                }

                return [$hand, $frames];
            };
            [$hand, $frames] = $state['stake'] > 0 ? DB::transaction($act, 3) : $act();
        } catch (ValidationException $error) {
            return response()->json($this->view($request, $hand) + ['errors' => $error->errors()], 422);
        }
        if ($hand === null) {
            return $this->conflict($request, $this->current($request));
        }

        if ($hand->store()['winner'] !== null) {
            if ($request->user() === null && $hand->store()['winner'] === 0) {
                $request->session()->put('vietcoin.guestReward', [
                    'id' => $state['id'], 'game' => 'lieng', 'amount' => Vietcoin::GUEST_REWARD,
                ]);
            }
        }
        $this->save($request, $hand);

        return response()->json($this->view($request, $hand) + ['frames' => $frames]);
    }

    /** @return array<string, list<string>> */
    public static function revisionRules(): array
    {
        return ['id' => ['required', 'uuid'], 'version' => ['required', 'integer:strict', 'min:0']];
    }

    /** @return array<string, list<string|Rule|In>> */
    public static function moveRules(bool $solo = false): array
    {
        $actions = ['check', 'call', 'raise', 'fold', 'all-in'];
        if ($solo) {
            $actions[] = 'computer';
        }

        return [
            ...self::revisionRules(),
            'action' => ['required', Rule::in($actions)],
            ...($solo ? ['batch' => ['sometimes', 'boolean:strict']] : []),
            'amount' => ['required_if:action,all-in', 'integer:strict', 'min:0'],
        ];
    }

    private function conflict(Request $request, ?Hand $hand): JsonResponse
    {
        return response()->json($this->view($request, $hand) + ['message' => 'Ván đã thay đổi hoặc chưa tới giờ chia bài.'], 409);
    }

    private function current(Request $request): ?Hand
    {
        /** @var State|null $state */
        $state = $request->session()->get('lieng.hand');
        if ($state === null || $state['mode'] !== 'computer' || $request->session()->get('lieng.owner') !== $request->user()?->id) {
            return null;
        }
        if ($state['winner'] === null && $state['stake'] > 0) {
            $userId = $request->user()?->id;
            $wager = $userId === null ? null : $this->soloWager($state['id'], $userId);

            return $wager === null ? null : new Hand($wager->solo_hand ?? $state);
        }

        return new Hand($state);
    }

    private function soloWager(string $id, int $userId, bool $lock = false): ?LiengWager
    {
        $query = LiengWager::query()->where('match_id', $id)->where('user_id', $userId)
            ->whereNull('room_id')->where('status', 'held')->where('expires_at', '>', now());

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function save(Request $request, Hand $hand): void
    {
        $request->session()->put([
            'lieng.hand' => $hand->store(), 'lieng.owner' => $request->user()?->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function view(Request $request, ?Hand $hand): array
    {
        $wallet = $this->wallet->liengProps($request, $hand?->store()['id']);

        return ['game' => $hand === null ? null : $this->wallet->liengView($hand, 0), ...$wallet];
    }
}

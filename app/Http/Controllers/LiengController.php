<?php

namespace App\Http\Controllers;

use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Lieng\Hand;
use App\Models\LiengWager;
use App\Phom\Hand as PhomHand;
use App\Poker\Hand as PokerHand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * @phpstan-import-type State from Hand
 * @phpstan-import-type State from PhomHand as PhomState
 * @phpstan-import-type State from PokerHand as PokerState
 */
final class LiengController extends Controller
{
    use CardGame;

    public function __construct(private readonly Vietcoin $wallet) {}

    public function show(Request $request): Response
    {
        $hand = $this->current($request);
        if ($hand !== null && $hand->usesWallet() && $request->user() !== null) {
            $this->wallet->exitSolo($request->user()->id, $hand->store()['id']);
        }
        $request->session()->forget([$this->game().'.hand', $this->game().'.owner']);

        return Inertia::render('lieng', $this->view($request, null) + [
            'csrfToken' => $request->session()->token(),
            'endpoints' => [
                'start' => route('games.'.$this->game().'.start', absolute: false),
                'act' => route('games.'.$this->game().'.act', absolute: false),
                'next' => route('games.'.$this->game().'.next', absolute: false),
                'leave' => route('games.'.$this->game().'.leave', absolute: false),
            ],
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['computer'])],
            'stake' => Vietcoin::stakeRules(),
        ]);
        $stake = $data['stake'] ?? 0;
        $user = $request->user();
        if ($stake > 0 && $user === null) {
            throw ValidationException::withMessages(['stake' => 'Đăng nhập để đặt Vietcoin.']);
        }
        $previous = $this->current($request);

        return $this->deal($request, $stake, $previous);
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

        return $this->deal($request, $previous->store()['stake'], $previous);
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

            if ($hand->usesWallet()) {
                VietcoinAccountant::collectBots($state['id']);
            }
            // The session lock also covers /next. A delayed deal for this hand
            // must not reserve a fresh stake after the player has left.
            $request->session()->forget([$this->game().'.hand', $this->game().'.owner']);
        }

        return response()->json(null, 204);
    }

    private function deal(Request $request, int $stake, Hand|PhomHand|PokerHand|null $previous): JsonResponse
    {
        $user = $request->user();
        $dealer = $previous === null ? 0 : ($previous->store()['dealer'] + 1) % $this->capacity();
        $deal = function () use ($previous, $stake, $dealer, $user): Hand|PhomHand|PokerHand {
            if ($previous !== null) {
                $this->closeSolo($previous, $user?->id);
            }
            $prior = $previous?->store();
            $players = [
                ['id' => $user?->id, 'name' => $user->name ?? 'Bạn', 'bot' => false],
                ...VietcoinAccountant::cardSeats($this->capacity() - 1, $this->game(), $stake, $prior['id'] ?? null, array_column($prior['seats'] ?? [], 'botId')),
            ];
            $hand = match ($this->game()) {
                'poker' => PokerHand::deal($players, 'computer', $stake, $previous === null ? count($players) - 3 : $dealer, $previous instanceof PokerHand ? $previous : null),
                'phom' => PhomHand::deal($players, 'computer', $stake, $dealer),
                default => Hand::deal($players, 'computer', $stake, $dealer, $previous instanceof Hand ? $previous : null),
            };
            if ($user !== null && ! $this->wallet->holdLieng($hand, [$user->id], previous: $previous?->store()['id'])) {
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

    private function closeSolo(Hand|PhomHand|PokerHand $hand, ?int $userId): void
    {
        if ($hand->store()['stake'] > 0 && $hand->nextAt() === null && $userId !== null
            && ($wager = $this->soloWager($hand->store()['id'], $userId, lock: true)) !== null) {
            $this->wallet->closeSoloLieng(Hand::restore($wager->solo_hand ?? $hand->store()));
        }
    }

    public function act(Request $request): JsonResponse
    {
        $data = $request->validate(self::moveRules(solo: true, phom: $this->phom()));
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
                $hand = Hand::restore($wager->solo_hand ?? $state);
                if ($action === 'computer' && $hand->computerTurn()) {
                    // End a batch at a live payment so the client sees the new balance.
                    $balances = $this->wallet->liengBalances($hand, lock: true);
                    $limit = ($data['batch'] ?? false) ? ($this->phom() ? 6 : $this->capacity() - 1) : 1;
                    for ($turn = 0; $turn < $limit && $hand->computerTurn(); $turn++) {
                        if ($turn > 0) {
                            $frames[] = $hand->view(0);
                        }
                        $hand->compute($balances);
                        if ($hand instanceof PhomHand && ($hand->store()['action'] ?? null) === 'take') {
                            break;
                        }
                    }
                } else {
                    $this->wallet->playLieng($hand, 0, $action, $data['card'] ?? $data['amount'] ?? null);
                }
                if ($hand->nextAt() !== null) {
                    $this->wallet->finishLieng($hand);
                } else {
                    $this->wallet->syncPhom($hand);
                    $wager?->update(['solo_hand' => $hand->store(), 'expires_at' => now()->addSeconds(Vietcoin::SOLO_PRESENCE_SECONDS)]);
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

        $this->save($request, $hand);

        return response()->json($this->view($request, $hand) + ['frames' => $frames]);
    }

    /** @return array<string, list<string>> */
    public static function revisionRules(): array
    {
        return ['id' => ['required', 'uuid'], 'version' => ['required', 'integer:strict', 'min:0']];
    }

    /** @return array<string, list<string|Rule|In>> */
    public static function moveRules(bool $solo = false, bool $phom = false): array
    {
        $actions = $phom ? ['draw', 'take', 'discard'] : ['check', 'call', 'raise', 'fold', 'all-in'];
        if ($solo) {
            $actions[] = 'computer';
        }

        return [
            ...self::revisionRules(),
            'action' => ['required', Rule::in($actions)],
            ...($solo ? ['batch' => ['sometimes', 'boolean:strict']] : []),
            ...($phom ? ['card' => ['required_if:action,discard', 'integer:strict', 'between:0,51']] : ['amount' => ['required_if:action,all-in', 'integer:strict', 'min:0']]),
        ];
    }

    private function conflict(Request $request, Hand|PhomHand|PokerHand|null $hand): JsonResponse
    {
        return response()->json($this->view($request, $hand) + ['message' => 'Ván đã thay đổi hoặc chưa tới giờ chia bài.'], 409);
    }

    private function current(Request $request): Hand|PhomHand|PokerHand|null
    {
        /** @var State|PhomState|PokerState|null $state */
        $state = $request->session()->get($this->game().'.hand');
        if ($state === null || $state['mode'] !== 'computer' || $request->session()->get($this->game().'.owner') !== $request->user()?->id) {
            return null;
        }
        if ($state['winner'] === null && $state['stake'] > 0) {
            $userId = $request->user()?->id;
            $wager = $userId === null ? null : $this->soloWager($state['id'], $userId);

            return $wager === null ? null : Hand::restore($wager->solo_hand ?? $state);
        }

        return Hand::restore($state);
    }

    private function soloWager(string $id, int $userId, bool $lock = false): ?LiengWager
    {
        $query = LiengWager::query()->where('game', $this->game())->where('match_id', $id)->where('user_id', $userId)
            ->whereNull('room_id')->where('status', 'held')->where('expires_at', '>', now());

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function save(Request $request, Hand|PhomHand|PokerHand $hand): void
    {
        if ($request->user() === null && ($hand instanceof PokerHand
            ? ($hand->view(0)['result']['outcome'] ?? null) === 'win' : $hand->store()['winner'] === 0)) {
            $request->session()->put('vietcoin.guestReward', [
                'id' => $hand->store()['id'], 'game' => $this->game(), 'amount' => Vietcoin::GUEST_REWARD,
            ]);
        }
        $request->session()->put([
            $this->game().'.hand' => $hand->store(), $this->game().'.owner' => $request->user()?->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function view(Request $request, Hand|PhomHand|PokerHand|null $hand): array
    {
        $wallet = $this->wallet->liengProps($request, $hand?->store()['id'], $this->game());

        return [...$this->cardProps(), 'game' => $hand === null ? null : $this->wallet->liengView($hand, 0), ...$wallet];
    }
}

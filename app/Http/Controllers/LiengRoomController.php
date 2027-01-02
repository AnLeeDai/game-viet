<?php

namespace App\Http\Controllers;

use App\Arcade\GameBots;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Lieng\Hand;
use App\Lieng\Loans;
use App\Lieng\Rooms;
use App\Models\LiengRoom;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class LiengRoomController extends Controller
{
    use CardGame;

    public function __construct(
        private readonly Vietcoin $wallet,
        private readonly Rooms $rooms,
        private readonly Loans $loans,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $invite = $request->query('ma');
        $mine = LiengRoom::query()->where('game', $this->game())->whereJsonContains('members', [['id' => $user->id]])
            ->latest('updated_at')->limit(12)->get()->filter(fn (LiengRoom $room): bool => $room->status() !== 'closed');
        $rooms = LiengRoom::query()->where('game', $this->game())->where('is_public', true)->where('waiting_until', '>', now())
            ->latest('id')->limit(30)->get()
            ->filter(fn (LiengRoom $room): bool => $room->memberIndex($user->id) === null && $room->occupied() < $this->capacity());

        return Inertia::render('lieng-rooms', [...$this->cardProps(),
            'rooms' => $rooms->map->summary()->values(),
            'mine' => $mine->map->summary()->values(),
            'invite' => is_string($invite) && preg_match('/^[A-Z0-9]{8}$/D', $invite) === 1 ? $invite : '',
            'roomUnavailable' => $request->session()->get($this->game().'.roomUnavailable') === true,
            'csrfToken' => $request->session()->token(),
            'endpoints' => $this->endpoints(['create', 'join']),
        ]);
    }

    public function create(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:40'], 'public' => ['required', 'boolean:strict'], 'balanced' => ['sometimes', 'boolean:strict'],
            'stake' => Vietcoin::stakeRules(),
        ]);
        $stake = $data['stake'] ?? 0;
        $this->wallet->checkBalance($user, $stake * $this->cardProps()['reserveMultiplier']);
        $room = LiengRoom::query()->create([
            'game' => $this->game(),
            'code' => Str::upper(Str::random(8)), 'name' => $data['name'], 'is_public' => $data['public'],
            'stake' => $stake, 'balanced' => $data['balanced'] ?? false, 'members' => [$this->newMember($user)], 'waiting_until' => now()->addMinutes(LiengRoom::WAITING_MINUTES),
        ]);

        return response()->json($room->summary(), 201);
    }

    public function join(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'code' => ['required', 'regex:/^[A-Z0-9]{8}$/iD'], 'preview' => ['sometimes', 'boolean:strict'],
            'stake' => Vietcoin::stakeRules(),
        ]);

        return DB::transaction(function () use ($data, $user): JsonResponse {
            $room = $this->find(strtoupper($data['code']));
            if ($room === null || ! $this->rooms->tick($room)) {
                return response()->json(['message' => 'Phòng này đã được dọn.'], 404);
            }
            if ($room->status() === 'closed') {
                throw ValidationException::withMessages(['code' => 'Phòng đã hết thời gian chờ.']);
            }
            if ($room->memberIndex($user->id) !== null) {
                return response()->json($room->summary());
            }
            if ($room->wasKicked($user->id)) {
                return response()->json(['kicked' => true, 'message' => 'Chủ phòng đã mời bạn rời bàn.'], 403);
            }
            if ($room->status() === 'playing' || $room->occupied() >= $this->capacity() || $room->settings()['proposal'] !== null) {
                throw ValidationException::withMessages(['code' => 'Phòng đã đầy, đang chơi hoặc đang biểu quyết.']);
            }
            if (($data['preview'] ?? false) || ! isset($data['stake']) || $room->stake !== $data['stake']) {
                return response()->json(['confirmStake' => $room->summary()], 409);
            }
            $this->wallet->checkBalance($user, $room->requiredBalance());
            $room->members = [...$room->members, $this->newMember($user)];
            $room->save();

            return response()->json($room->summary());
        }, 3);
    }

    public function show(Request $request, string $code): Response|RedirectResponse
    {
        $user = $this->user($request);

        return DB::transaction(function () use ($request, $code, $user): Response|RedirectResponse {
            $room = $this->find($code);
            if ($room === null || ! $this->rooms->tick($room)) {
                return to_route('games.'.$this->game().'.rooms.index')->with($this->game().'.roomUnavailable', true);
            }
            if ($room->memberIndex($user->id) === null) {
                return $room->wasKicked($user->id)
                    ? to_route('games.'.$this->game().'.rooms.index')->with($this->game().'.roomUnavailable', true)
                    : to_route('games.'.$this->game().'.rooms.index', ['ma' => $code]);
            }
            $this->touch($room, $user);

            return Inertia::render('lieng', $this->payload($request, $room, $user) + [...$this->cardProps(),
                'csrfToken' => $request->session()->token(),
                'endpoints' => $this->endpoints(['sync', 'ready', 'deal', 'move', 'leave', 'propose', 'vote', 'request-stake', 'bots', 'kick', 'loan', 'loan-reply', 'loan-request'], $code),
            ]);
        }, 3);
    }

    public function sync(Request $request, string $code): JsonResponse
    {
        $revision = $request->input('revision');
        if (is_string($revision) && $revision !== '') {
            $user = $this->user($request);
            $room = LiengRoom::query()->where('game', $this->game())->where('code', $code)->first();
            if ($room !== null && $revision === $this->syncRevision($room, $user->id)) {
                return response()->json(null, 204, ['Cache-Control' => 'private, no-store']);
            }
        }

        return $this->operate($request, $code, fn (): null => null);
    }

    // Only skip the locked tick when no timer, presence or wallet work is due.
    private function syncRevision(LiengRoom $room, int $viewer): ?string
    {
        $member = $room->memberIndex($viewer);
        $now = now()->getTimestamp();
        $hand = $room->hand;
        $settings = $room->settings();
        if ($member === null || $hand === null || $room->status() !== 'playing'
            || $settings['paused'] || $settings['proposal'] !== null
            || $room->members[$member]['seen'] <= $now - 3
            || array_any($room->members, fn (array $player) => $player['seen'] <= $now - LiengRoom::PRESENCE_SECONDS)
            || ($hand['deadline'] !== null && $hand['deadline'] <= $now)
            || $room->match()?->botDue()
            || ($hand['stake'] > 0 && $hand['seats'][$hand['turn']]['id'] === $viewer)) {
            return null;
        }

        return hash('xxh128', json_encode([
            $viewer, $hand['id'], $hand['version'], $room->stake, array_column($room->members, 'id'), $settings,
        ], JSON_THROW_ON_ERROR));
    }

    public function ready(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['ready' => ['required', 'boolean:strict'], 'resumeLoan' => ['sometimes', 'uuid'], 'stake' => ['required', 'integer:strict', 'min:0', 'max:'.Vietcoin::MAX_STAKE]]);

        $ready = $request->boolean('ready');

        return $this->operate($request, $code, function (LiengRoom $room, User $user, int $member) use ($data, $ready): ?int {
            $resume = $room->members[$member]['resumeLoan'] ?? null;
            if ($resume !== null || isset($data['resumeLoan'])) {
                if (! $ready || $resume !== ($data['resumeLoan'] ?? null) || $room->status() !== 'finished') {
                    return 409;
                }
            } else {
                $this->waiting($room);
            }
            if ($data['stake'] !== $room->stake) {
                throw ValidationException::withMessages(['stake' => 'Mức cược vừa đổi. Hãy kiểm tra lại mức cược.']);
            }
            if ($ready) {
                $this->wallet->checkBalance($user, $room->requiredBalance());
            }
            $members = $room->members;
            if (isset($members[$member])) {
                $members[$member]['ready'] = $ready;
                if ($resume !== null) {
                    unset($members[$member]['resumeLoan']);
                    $settings = $room->settings();
                    $settings['dealAfter'] = max($settings['dealAfter'], now()->getTimestamp() + Hand::BETWEEN_SECONDS);
                    $settings['paused'] = false;
                    $settings['notice'] = null;
                    $room->table_settings = $settings;
                }
                $room->members = $members;
                $room->save();
            }

            return null;
        });
    }

    public function deal(Request $request, string $code): JsonResponse
    {
        return $this->operate($request, $code, function (LiengRoom $room, User $user, int $member): ?int {
            abort_unless($member === 0, 403);
            $settings = $room->settings();
            if ($room->status() === 'playing' || $room->status() === 'closed' || $settings['proposal'] !== null
                || ($settings['running'] && ! $settings['paused']) || $settings['dealAfter'] > now()->getTimestamp()) {
                throw ValidationException::withMessages(['ready' => 'Bàn sẽ tự chia khi đến giờ.']);
            }
            if ($room->awaitingResume() || $room->occupied() < 2 || ($room->hand === null && in_array(false, array_column($room->members, 'ready'), true))) {
                throw ValidationException::withMessages(['ready' => 'Cần ít nhất hai ghế và tất cả người chơi đã sẵn sàng.']);
            }
            if (! $this->rooms->deal($room)) {
                throw ValidationException::withMessages(['stake' => 'Có người chưa đủ mức cọc.']);
            }

            return null;
        });
    }

    public function move(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(LiengController::moveRules(phom: $this->phom()));

        return $this->operate($request, $code, function (LiengRoom $room, User $user) use ($data): ?int {
            $hand = $room->match();
            if ($hand === null || $hand->store()['id'] !== $data['id'] || $hand->store()['version'] !== $data['version']) {
                return 409;
            }
            $seat = $hand->viewersSeat($user->id);
            abort_if($seat === null, 403);
            $this->wallet->playLieng($hand, $seat, $data['action'], $data['card'] ?? $data['amount'] ?? null);
            $this->rooms->saveHand($room, $hand);

            return null;
        });
    }

    public function propose(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['stake' => self::stakeRules()]);

        return $this->operate($request, $code, function (LiengRoom $room, User $user, int $member) use ($data): null {
            abort_unless($member === 0, 403);
            $this->rooms->propose($room, $data['stake']);

            return null;
        });
    }

    public function vote(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'uuid'], 'agree' => ['required', 'boolean:strict']]);

        return $this->operate($request, $code, function (LiengRoom $room, User $user) use ($data): ?int {
            $settings = $room->settings();
            $proposal = $settings['proposal'];
            if ($proposal === null || $proposal['id'] !== $data['id'] || $proposal['endsAt'] <= now()->getTimestamp()
                || ! array_key_exists($user->id, $proposal['votes'])) {
                return 409;
            }
            $proposal['votes'][$user->id] = $data['agree'];
            $settings['proposal'] = $proposal;
            $room->table_settings = $settings;
            $room->save();
            $this->rooms->resolveVote($room);

            return null;
        });
    }

    public function requestStake(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['stake' => self::stakeRules()]);

        return $this->operate($request, $code, function (LiengRoom $room, User $user, int $member) use ($data): null {
            abort_if($member === 0, 403);
            if ($data['stake'] <= $room->stake) {
                throw ValidationException::withMessages(['stake' => 'Nhập mức cọc cao hơn mức hiện tại.']);
            }
            $settings = $room->settings();
            $settings['requests'][$user->id] = $data['stake'];
            $room->table_settings = $settings;
            $room->save();

            return null;
        });
    }

    public function bots(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['count' => ['required', 'integer:strict', 'min:0', 'max:5']]);

        return $this->operate($request, $code, function (LiengRoom $room, User $user, int $member) use ($data): null {
            abort_unless($member === 0, 403);
            if ($this->capacity() < $data['count'] + count($room->members)) {
                throw ValidationException::withMessages(['count' => 'Bàn có tối đa '.$this->capacity().' ghế.']);
            }
            $settings = $room->settings();
            if ($data['count'] < $settings['bots'] && $room->hand !== null) {
                VietcoinAccountant::collectBots($room->hand['id'], array_column(GameBots::liengSeats($data['count'], $this->game(), array_column($room->hand['seats'], 'botId')), 'botId'));
            }
            $settings['bots'] = $data['count'];
            $room->table_settings = $settings;
            $room->save();

            return null;
        });
    }

    public function leave(Request $request, string $code): JsonResponse
    {
        $finished = $request->validate(['finishedHand' => ['sometimes', 'uuid']])['finishedHand'] ?? null;

        return $this->operate($request, $code, function (LiengRoom $room, User $user, int $member) use ($finished): int {
            // Another player's sync may already have dealt the next hand.
            // Closing the previous result must never fold that new hand.
            if ($finished !== null && ($room->status() !== 'finished' || $room->hand['id'] !== $finished)) {
                return 409;
            }
            $members = $room->members;
            array_splice($members, $member, 1);
            $room->members = $members;
            $this->loans->cancelOffers($room, $user->id);
            $hand = $room->match();
            if ($hand?->usesWallet()) {
                VietcoinAccountant::collectBots($hand->store()['id']);
            }
            if ($hand !== null && ($seat = $hand->viewersSeat($user->id)) !== null) {
                $hand->leave($seat);
            }
            if ($members === []) {
                if ($hand !== null) {
                    $hand->finishDepartedTable();
                    $this->wallet->finishLieng($hand);
                    $room->hand = $hand->store();
                }
                $this->rooms->removeRoom($room);
            } elseif ($hand !== null) {
                $this->rooms->saveHand($room, $hand);
            } else {
                $room->save();
            }

            return 204;
        });
    }

    public function kick(Request $request, string $code): JsonResponse
    {
        $targetId = $request->validate(['userId' => ['required', 'integer:strict', 'min:1']])['userId'];

        return $this->operate($request, $code, function (LiengRoom $room, User $user, int $member) use ($targetId): ?int {
            $target = $this->fundingTarget($room, $user, $member, $targetId);
            if (! isset($this->rooms->shortages($room, lock: true)[$targetId])) {
                return 409;
            }
            $members = $room->members;
            if ($room->hand !== null) {
                VietcoinAccountant::collectBots($room->hand['id']);
            }
            array_splice($members, $target, 1);
            $room->members = $members;
            $settings = $room->settings();
            $now = now()->getTimestamp();
            $settings['kicked'] = array_filter($settings['kicked'] ?? [], fn (int $until): bool => $until > $now);
            $settings['kicked'][$targetId] = $now + LiengRoom::PRESENCE_SECONDS;
            unset($settings['requests'][$targetId]);
            $room->table_settings = $settings;
            $this->loans->cancelOffers($room, $targetId);
            $room->save();

            return null;
        });
    }

    public function loan(Request $request, string $code): JsonResponse
    {
        $data = $request->validate([
            'userId' => ['required', 'integer:strict', 'min:1'],
            'amount' => ['required', 'integer:strict', 'min:1', 'max:'.Vietcoin::MAX_BALANCE],
            'shortfall' => ['sometimes', 'integer:strict', 'min:1'],
        ]);

        return $this->operate($request, $code, function (LiengRoom $room, User $user, int $member) use ($data): ?int {
            $this->fundingTarget($room, $user, $member, $data['userId']);
            $missing = $this->rooms->shortages($room)[$data['userId']] ?? null;
            if ($missing === null || $missing !== ($data['shortfall'] ?? $missing)) {
                return 409;
            }
            $this->loans->offer($room, $user, $data['userId'], $data['amount'], $missing);

            return null;
        });
    }

    public function loanReply(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'uuid'], 'accept' => ['required', 'boolean:strict']]);

        return $this->operate($request, $code, fn (LiengRoom $room, User $user): int => $this->loans->respond($room, $user, $data['id'], $data['accept']) ? 200 : 409);
    }

    public function requestLoan(Request $request, string $code): JsonResponse
    {
        $data = $request->validate([
            'userId' => ['required', 'integer:strict', 'min:1'],
            'amount' => ['required', 'integer:strict', 'min:1', 'max:'.Vietcoin::MAX_BALANCE],
            'shortfall' => ['sometimes', 'integer:strict', 'min:1'],
        ]);

        return $this->operate($request, $code, function (LiengRoom $room, User $user) use ($data): ?int {
            if ($user->id === $data['userId'] || $room->memberIndex($data['userId']) === null) {
                return 409;
            }
            $missing = $this->rooms->shortages($room)[$user->id] ?? null;
            if ($missing === null || $missing !== ($data['shortfall'] ?? $missing)) {
                return 409;
            }
            $this->loans->request($room, $user, $data['userId'], $data['amount'], $missing);

            return null;
        });
    }

    private function fundingTarget(LiengRoom $room, User $host, int $member, int $targetId): int
    {
        abort_if($member !== 0 || $host->id === $targetId, 403);
        $target = $room->memberIndex($targetId);
        abort_if($target === null, 409);

        return $target;
    }

    /**
     * @param  callable(LiengRoom, User, int): ?int  $action
     */
    private function operate(Request $request, string $code, callable $action): JsonResponse
    {
        $user = $this->user($request);

        return DB::transaction(function () use ($request, $code, $user, $action): JsonResponse {
            $room = $this->find($code);
            $leaving = $request->routeIs('games.'.$this->game().'.rooms.leave');
            $funding = $request->routeIs('games.'.$this->game().'.rooms.loan*');
            if ($funding && $room !== null && ! $room->acceptsFunding()) {
                return response()->json(['message' => 'Chỉ xử lý khoản vay khi bàn đang chờ giữa các ván.'], 409);
            }
            if ($room === null || ! $this->rooms->tick($room, autoDeal: ! $leaving && ! $funding)) {
                return response()->json(['message' => 'Phòng này đã được dọn.'], 404);
            }
            $member = $room->memberIndex($user->id);
            if ($member === null && $room->wasKicked($user->id)) {
                return response()->json(['kicked' => true, 'message' => 'Chủ phòng đã mời bạn rời bàn.'], 403);
            }
            abort_if($member === null, 403);
            if ($room->status() === 'closed' && ! $leaving && ! $request->routeIs('games.'.$this->game().'.rooms.sync')) {
                return response()->json($this->payload($request, $room, $user), 409);
            }
            $this->touch($room, $user);
            $status = $action($room, $user, $member) ?? 200;
            if ($status === 204) {
                return response()->json(null, 204);
            }

            return response()->json($this->payload($request, $room, $user), $status, ['Cache-Control' => 'private, no-store']);
        }, 3);
    }

    private function find(string $code): ?LiengRoom
    {
        return LiengRoom::query()->where('game', $this->game())->where('code', $code)->lockForUpdate()->first();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return $user;
    }

    /** @return array{id: int, name: string, ready: bool, seen: int} */
    private function newMember(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'ready' => false, 'seen' => now()->getTimestamp()];
    }

    private function touch(LiengRoom $room, User $user): void
    {
        $members = $room->members;
        $index = $room->memberIndex($user->id);
        if ($index !== null && $members[$index]['seen'] <= now()->getTimestamp() - 3) {
            $members[$index]['seen'] = now()->getTimestamp();
            $room->members = $members;
            $room->save();
        }
    }

    private function waiting(LiengRoom $room): void
    {
        if ($room->hand !== null || $room->status() === 'closed') {
            throw ValidationException::withMessages(['ready' => 'Phòng hiện không còn ở trạng thái chờ.']);
        }
    }

    /** @return list<string> */
    private static function stakeRules(): array
    {
        return ['required', 'integer:strict', 'min:0', 'max:'.Vietcoin::MAX_STAKE];
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, LiengRoom $room, User $user): array
    {
        $hand = $room->match();
        $settings = $room->settings();
        $proposal = $settings['proposal'];
        $members = $room->members;
        $ids = array_column($members, 'id');
        $votes = $proposal === null ? [] : array_intersect_key($proposal['votes'], array_flip($ids));
        $nextAt = $hand?->nextAt();
        $shortages = $this->rooms->shortages($room);
        $host = $ids[0] === $user->id;
        $pending = $shortages !== []
            ? $this->loans->pending($room)->whereIn('borrower_id', array_keys($shortages))->get()
            : collect();
        $offers = $pending->where('status', 'offered')->where('lender_id', $ids[0])->keyBy('borrower_id');
        $mine = $offers->get($user->id);
        $missing = $shortages[$user->id] ?? 0;
        $requests = $pending->where('status', 'requested')->filter(
            fn ($loan): bool => $loan->matchesShortfall($shortages[$loan->borrower_id] ?? 0),
        );
        $requested = $requests->firstWhere('borrower_id', $user->id);
        $affected = [];
        if ($host) {
            foreach ($members as $member) {
                if ($member['id'] !== $user->id && isset($shortages[$member['id']])) {
                    $amount = $shortages[$member['id']];
                    $affected[] = ['id' => $member['id'], 'name' => $member['name'], 'amount' => $amount,
                        'waitingForReply' => $offers->get($member['id'])?->matchesShortfall($amount) ?? false];
                }
            }
        }

        $wallet = $this->wallet->liengProps($request, $room->hand['id'] ?? null, $this->game());

        return [
            'game' => $hand === null ? null : $this->wallet->liengView($hand, $hand->viewersSeat($user->id)),
            'room' => $room->summary() + [
                'revision' => $this->syncRevision($room, $user->id),
                'members' => array_map(fn (array $member): array => [
                    'id' => $member['id'], 'name' => $member['name'], 'ready' => $member['ready'],
                ], $room->members),
                'waitingUntil' => $room->waiting_until?->getTimestamp(),
                'serverTime' => now()->getTimestampMs(),
                'bots' => $settings['bots'], 'running' => $settings['running'], 'paused' => $settings['paused'],
                'botSeats' => GameBots::liengSeats($settings['bots'], $this->game(), array_column($room->hand['seats'] ?? [], 'botId')),
                'dealAfter' => $settings['dealAfter'] > 0 ? $settings['dealAfter'] : null,
                'nextAt' => ! $room->awaitingResume() && $settings['running'] && ! $settings['paused'] && $proposal === null && $shortages === []
                    && $room->occupied() >= 2 && $nextAt !== null ? max($nextAt, $settings['dealAfter']) : null,
                'notice' => $settings['notice'],
                'funding' => [
                    'required' => $room->requiredBalance(), 'missing' => $missing, 'hasShortage' => $shortages !== [],
                    'affected' => $affected, 'offer' => $mine !== null && $mine->matchesShortfall($missing) ? [
                        'id' => $mine->id, 'amount' => $mine->amount, 'lenderName' => $mine->lender_name,
                    ] : null,
                    'lenders' => $missing === 0 ? [] : array_values(array_map(
                        fn (array $member): array => ['id' => $member['id'], 'name' => $member['name']],
                        array_filter($members, fn (array $member): bool => $member['id'] !== $user->id),
                    )),
                    'requestedFrom' => $requested?->lender_name, 'requestedAmount' => $requested?->amount,
                    'resumeLoan' => $members[$room->memberIndex($user->id)]['resumeLoan'] ?? null,
                    'awaitingResume' => $room->awaitingResume(),
                    'requests' => array_values($requests->where('lender_id', $user->id)
                        ->map(fn ($loan): array => ['id' => $loan->id, 'borrowerId' => $loan->borrower_id, 'name' => $loan->borrower_name, 'amount' => $loan->amount])->all()),
                ],
                'proposal' => $proposal === null ? null : [
                    'id' => $proposal['id'], 'stake' => $proposal['stake'], 'endsAt' => $proposal['endsAt'],
                    'yes' => count(array_filter($votes, fn (?bool $vote): bool => $vote === true)),
                    'no' => count(array_filter($votes, fn (?bool $vote): bool => $vote === false)),
                    'total' => count($votes), 'mine' => $votes[$user->id] ?? null,
                ],
                'requests' => $ids[0] === $user->id ? array_values(array_filter(array_map(
                    fn (array $member): ?array => isset($settings['requests'][$member['id']])
                        ? ['id' => $member['id'], 'name' => $member['name'], 'stake' => $settings['requests'][$member['id']]] : null,
                    $members,
                ))) : [],
                'requestedStake' => $settings['requests'][$user->id] ?? null,
            ],
            ...$wallet,
        ];
    }

    /** @param list<string> $actions
     * @return array<string, string>
     */
    private function endpoints(array $actions, ?string $code = null): array
    {
        $urls = [];
        foreach ($actions as $action) {
            $urls[$action] = route('games.'.$this->game().'.rooms.'.$action, $code === null ? [] : ['code' => $code], absolute: false);
        }

        return $urls;
    }
}

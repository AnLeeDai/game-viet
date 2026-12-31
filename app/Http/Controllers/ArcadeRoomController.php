<?php

namespace App\Http\Controllers;

use App\Arcade\Vietcoin;
use App\Chess\ChessMatch;
use App\Models\ChessRoom;
use App\Pool\PoolMatch;
use App\Xiangqi\XiangqiMatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** @phpstan-import-type RematchOffer from ChessRoom */
abstract class ArcadeRoomController extends Controller
{
    protected const GAME = 'chess';

    protected const ACTIONS = ['move'];

    public function __construct(protected readonly Vietcoin $wallet) {}

    public function index(Request $request): Response
    {
        $player = $this->player($request);
        $invite = $request->query('ma');
        $rooms = $this->roomQuery()->where('is_public', true)
            ->whereNull('black_player')->whereNull('closed_at')
            ->where('white_player', 'like', 'user:%')
            ->where('created_at', '>', now()->subMinutes(ChessRoom::WAITING_MINUTES))
            ->where(fn (Builder $visible) => $visible
                ->whereNull('presence_grace_until')->orWhere('presence_grace_until', '>', now())
                ->orWhereHas('presences', fn (Builder $presence) => $presence->where('expires_at', '>', now())))
            ->where('white_player', '!=', $player)
            ->latest()->limit(20)->get();
        $mine = $this->roomQuery()->where(fn (Builder $mine) => $mine
            ->where('white_player', $player)->orWhere('black_player', $player))
            ->latest('updated_at')->limit(12)->get();

        return Inertia::render(static::GAME.'-rooms', [
            'rooms' => $rooms->map(fn (ChessRoom $room) => $this->roomDetails($room, 'waiting')),
            'mine' => $mine->map(fn (ChessRoom $room) => $this->roomDetails($room, $room->status()))
                ->filter(fn (array $room): bool => in_array($room['status'], ['waiting', 'ready', 'playing'], true))->values(),
            'invite' => is_string($invite) && preg_match('/^[A-Z0-9]{8}$/D', $invite) ? $invite : '',
            'roomUnavailable' => $request->session()->get(static::GAME.'.roomUnavailable') === true,
            'csrfToken' => $request->session()->token(),
            'endpoints' => [
                'create' => route($this->roomRoute('create'), absolute: false),
                'join' => route($this->roomRoute('join'), absolute: false),
            ],
        ]);
    }

    public function show(Request $request, string $code): Response|RedirectResponse
    {
        return DB::transaction(function () use ($request, $code) {
            $room = $this->roomQuery()->where('code', $code)->lockForUpdate()->first();
            if ($room === null || $room->vacant()) {
                if ($room !== null) {
                    $this->deleteRoom($room);
                }

                return redirect()->route($this->roomRoute('index'))->with(static::GAME.'.roomUnavailable', true);
            }
            $player = $this->player($request);
            $color = $room->color($player);
            if ($color === null) {
                return redirect()->route($this->roomRoute('index'), ['ma' => $code]);
            }
            $match = $room->restoreMatch();
            if (isset($room->match['positions']) || isset($room->match['boards'])) {
                $room->match = $match->store();
                $room->save();
            }
            $roomStatus = $room->status($match);
            $presence = null;
            if ($roomStatus !== 'closed') {
                $presence = (string) Str::uuid();
                $room->registerPresence($presence, $player, $color);
            }

            return Inertia::render(static::GAME, [
                'game' => $match->snapshot($color, $roomStatus === 'playing'),
                ...$this->wallet->playProps($request, $match->id),
                'room' => $this->roomDetails($room, $roomStatus),
                'presence' => $presence,
                'csrfToken' => $request->session()->token(),
                'endpoints' => $this->roomEndpoints($code),
            ]);
        }, 3);
    }

    public function create(Request $request): JsonResponse
    {
        /** @var array{name: string, public: bool, stake?: int} $settings */
        $settings = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:40'],
            'public' => ['required', 'boolean:strict'],
            'stake' => Vietcoin::stakeRules(),
        ]);
        $this->wallet->checkBalance($request->user(), $settings['stake'] ?? 0);
        $match = $this->newMatch();
        $room = ChessRoom::query()->create([
            'game_type' => static::GAME,
            'code' => Str::upper(Str::random(8)),
            'name' => $settings['name'],
            'is_public' => $settings['public'],
            'white_player' => $this->player($request),
            'match' => $match->store(),
            'vietcoin_stake' => $settings['stake'] ?? 0,
            'presence_grace_until' => now()->addSeconds(20),
        ]);

        return response()->json($this->roomDetails($room, 'waiting'), 201);
    }

    public function join(Request $request): JsonResponse
    {
        $code = $request->input('code');
        if (is_string($code)) {
            $request->merge(['code' => Str::upper(trim($code))]);
        }
        /** @var array{code: string, stake?: int, preview?: bool} $data */
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]{8}$/D'],
            'stake' => Vietcoin::stakeRules(),
            'preview' => ['sometimes', 'boolean:strict'],
        ]);
        $player = $this->player($request);

        return DB::transaction(function () use ($data, $player, $request) {
            $room = $this->room($data['code'], lock: true);
            if ($room->vacant()) {
                $this->deleteRoom($room);

                return response()->json(['message' => 'Phòng này đã giải tán.'], 404);
            }
            if ($room->color($player) !== null) {
                return response()->json($this->roomDetails($room, $room->status()));
            }

            $status = $room->status();
            if ($status !== 'waiting' || ! Str::startsWith($room->white_player, 'user:')) {
                throw ValidationException::withMessages([
                    'code' => $status === 'ready' || $status === 'playing' || $status === 'finished'
                        ? 'Phòng này đã đủ hai người.'
                        : 'Phòng này không còn nhận người chơi.',
                ]);
            }
            if (($data['preview'] ?? false) || $room->vietcoin_stake !== ($data['stake'] ?? 0)) {
                return response()->json(['confirmStake' => $this->roomDetails($room, $status)], 409);
            }
            $this->wallet->checkBalance($request->user(), $room->vietcoin_stake);
            $room->black_player = $player;
            $room->save();

            return response()->json($this->roomDetails($room, 'ready'));
        }, 3);
    }

    public function sync(Request $request, string $code): JsonResponse
    {
        $request->validate(['presence' => ['sometimes', 'uuid']]);
        $lease = $request->query('presence');
        if (is_string($lease)) {
            return DB::transaction(function () use ($request, $code, $lease) {
                $room = $this->room($code, lock: true);
                $color = $this->memberColor($request, $room);
                if ($room->vacant()) {
                    $this->deleteRoom($room);

                    return response()->json(['message' => 'Phòng này đã giải tán.'], 404);
                }
                if ($room->status() !== 'closed') {
                    $player = $this->player($request);
                    $current = $room->presences()->whereKey($lease)->where('player', $player)
                        ->where('departing', false)->first();
                    if ($current === null) {
                        return response()->json(['message' => 'Hãy tải lại trang để kết nối lại với phòng.'], 410);
                    }
                    if ($current->expires_at->isFuture()) {
                        $current->update(['expires_at' => now()->addSeconds(ChessRoom::PRESENCE_SECONDS)]);
                    } else {
                        $room->registerPresence($lease, $player, $color);
                    }
                    $this->forfeitAbsent($room);
                }

                return $this->syncResponse($request, $room, $color);
            }, 3);
        }
        $room = $this->room($code);

        return $this->syncResponse($request, $room, $this->memberColor($request, $room));
    }

    private function syncResponse(Request $request, ChessRoom $room, string $color): JsonResponse
    {
        $match = $room->restoreMatch();
        $status = $room->status($match);
        $ready = $status === 'ready' ? $room->readiness() : ['w' => false, 'b' => false];
        if ($request->query('id', $match->id) === $match->id
            && $request->integer('version', -1) === $match->version()
            && $request->query('status') === $status
            && $request->query('ready', '00') === ((int) $ready['w']).((int) $ready['b'])
            && ($request->query('rematch') ?? '') === $room->rematchRevision()) {
            return response()->json(null, 204, ['Cache-Control' => 'no-store']);
        }

        return $this->gameResponse($room, $match, $color, $match->ply() - 1, $status);
    }

    public function ready(Request $request, string $code): JsonResponse
    {
        /** @var array{id: string, version: int, ready: bool} $selection */
        $selection = $request->validate([...$this->revisionRules(), 'ready' => ['required', 'boolean:strict']]);

        return DB::transaction(function () use ($request, $code, $selection) {
            $room = $this->room($code, lock: true);
            $color = $this->memberColor($request, $room);
            $match = $room->restoreMatch();
            $status = $room->status($match);
            if ($match->id !== $selection['id'] || $match->version() !== $selection['version'] || $status !== 'ready') {
                return $this->gameResponse($room, $match, $color, $match->ply(), $status, 409);
            }
            if (! $room->isPresent($this->player($request))) {
                throw ValidationException::withMessages(['ready' => 'Hãy tải lại trang để kết nối lại với phòng.']);
            }
            if ($selection['ready']) {
                $this->wallet->checkBalance($request->user(), $room->vietcoin_stake);
            }
            $room->setReady($color, $selection['ready']);
            $ready = $room->readiness();
            $room->white_ready = $ready['w'];
            $room->black_ready = $ready['b'];
            if ($ready['w'] && $ready['b']) {
                $this->wallet->startRoom($room, $match->id);
                $room->started_at = now();
            }
            $room->save();

            return $this->gameResponse($room, $match, $color, 0, $room->status($match));
        }, 3);
    }

    public function leave(Request $request, string $code): JsonResponse
    {
        /** @var array{presence: string, defer?: bool|int|string} $selection */
        $selection = $request->validate(['presence' => ['required', 'uuid'], 'defer' => ['sometimes', 'boolean']]);

        return DB::transaction(function () use ($request, $code, $selection) {
            $room = $this->roomQuery()->where('code', $code)->lockForUpdate()->first();
            if ($room === null) {
                return response()->json(null, 204);
            }
            $color = $this->memberColor($request, $room);
            $player = $this->player($request);
            $lease = $room->presences()->whereKey($selection['presence'])->where('player', $player)->first();

            if ($lease !== null && $request->boolean('defer')) {
                $expires = now()->addSeconds(ChessRoom::RELOAD_GRACE_SECONDS);
                $lease->update([
                    'departing' => true,
                    'expires_at' => $lease->expires_at->lt($expires) ? $lease->expires_at : $expires,
                ]);
            } elseif ($lease !== null) {
                $lease->delete();
                if ($room->vacant()) {
                    $this->deleteRoom($room);
                } elseif ($room->started_at === null && ! $room->isPresent($player)) {
                    $room->setReady($color, false);
                    $room->save();
                } else {
                    $this->forfeitAbsent($room);
                }
            }

            return response()->json(null, 204);
        }, 3);
    }

    public function resign(Request $request, string $code): JsonResponse
    {
        /** @var array{id: string, version: int} $revision */
        $revision = $request->validate($this->revisionRules());

        return DB::transaction(function () use ($request, $code, $revision) {
            $room = $this->room($code, lock: true);
            $color = $this->memberColor($request, $room);
            $match = $room->restoreMatch();
            $status = $room->status($match);
            if ($match->id !== $revision['id'] || $match->version() !== $revision['version']) {
                return $this->gameResponse($room, $match, $color, $match->ply(), $status, 409);
            }
            if ($status !== 'playing') {
                throw ValidationException::withMessages(['move' => 'Ván đấu chưa bắt đầu hoặc đã kết thúc.']);
            }
            $this->resignRoom($room, $match, $color);

            return $this->gameResponse($room, $match, $color, $match->ply(), 'finished');
        }, 3);
    }

    public function close(Request $request, string $code): JsonResponse
    {
        return DB::transaction(function () use ($request, $code) {
            $room = $this->room($code, lock: true);
            abort_unless($this->memberColor($request, $room) === 'w', 403);
            $match = $room->restoreMatch();
            $status = $room->status($match);
            if ($status === 'ready' || $status === 'playing' || $status === 'finished') {
                return $this->gameResponse($room, $match, 'w', $match->ply(), $status, 409);
            }
            if ($status === 'waiting') {
                $room->closed_at = now();
                $room->save();
            }

            return $this->gameResponse($room, $match, 'w', $match->ply(), 'closed');
        }, 3);
    }

    public function rematch(Request $request, string $code): JsonResponse
    {
        /** @var array{id: string, version: int, action: 'offer'|'accept'|'decline'|'cancel', offer?: ?string, stake?: int} $selection */
        $selection = $request->validate([
            ...$this->revisionRules(),
            'action' => ['required', Rule::in(['offer', 'accept', 'decline', 'cancel'])],
            'offer' => ['nullable', 'required_unless:action,offer', 'uuid'],
            'stake' => Vietcoin::stakeRules(),
        ]);

        return DB::transaction(function () use ($request, $code, $selection) {
            $room = $this->room($code, lock: true);
            $color = $this->memberColor($request, $room);
            $match = $room->restoreMatch();
            $status = $room->status($match);
            $offer = $room->rematch;
            $action = $selection['action'];

            if ($match->id !== $selection['id'] || $match->version() !== $selection['version']) {
                return $this->gameResponse($room, $match, $color, $match->ply(), $status, 409);
            }
            if ($status !== 'finished') {
                throw ValidationException::withMessages(['action' => 'Có thể mời đánh lại sau khi ván kết thúc.']);
            }

            if ($action === 'offer') {
                if ($offer !== null && $offer['status'] === 'pending') {
                    return $this->gameResponse(
                        $room, $match, $color, $match->ply(), $status, $offer['by'] === $color ? 200 : 409,
                    );
                }
                $stake = $selection['stake'] ?? $room->vietcoin_stake;
                $this->wallet->checkBalance($request->user(), $stake);
                $room->rematch = ['id' => (string) Str::uuid(), 'by' => $color, 'status' => 'pending', 'stake' => $stake];
            } else {
                if ($offer === null || $offer['status'] !== 'pending' || $offer['id'] !== ($selection['offer'] ?? null)) {
                    return $this->gameResponse($room, $match, $color, $match->ply(), $status, 409);
                }
                if (($action === 'cancel') !== ($offer['by'] === $color)) {
                    abort(403);
                }
                if ($action === 'accept') {
                    abort_if($room->black_player === null, 409);
                    [$room->white_player, $room->black_player] = [$room->black_player, $room->white_player];
                    $room->vietcoin_stake = $offer['stake'] ?? $room->vietcoin_stake;
                    $match = $this->newMatch();
                    $this->wallet->startRoom($room, $match->id);
                    $room->match = $match->store();
                    $room->rematch = null;
                    $room->started_at = now();
                    $room->save();

                    return $this->gameResponse($room, $match, $color === 'w' ? 'b' : 'w', 0, 'playing');
                }
                $room->rematch = $action === 'decline' ? array_replace($offer, ['status' => 'declined']) : null;
            }

            $room->save();

            return $this->gameResponse($room, $match, $color, $match->ply(), $status);
        }, 3);
    }

    private function deleteRoom(ChessRoom $room): void
    {
        $this->wallet->refundRoom($room);
        $room->delete();
    }

    private function forfeitAbsent(ChessRoom $room): void
    {
        if ($room->vietcoin_stake === 0 || $room->started_at === null || $room->black_player === null) {
            return;
        }
        $match = $room->restoreMatch();
        if ($room->status($match) !== 'playing') {
            return;
        }
        // A closing tab keeps its short reload lease until the browser can reconnect.
        $active = $room->presences()->where('expires_at', '>', now())->pluck('player');
        $white = $active->contains($room->white_player);
        $black = $active->contains($room->black_player);
        if ($white !== $black) {
            $this->resignRoom($room, $match, $white ? 'b' : 'w');
        }
    }

    private function resignRoom(ChessRoom $room, ChessMatch|PoolMatch|XiangqiMatch $match, string $color): void
    {
        if ($match instanceof ChessMatch) {
            $match->resign($match->position(), $color);
        } else {
            $match->resign($color);
        }
        $this->saveResult($room, $match);
    }

    protected function saveResult(ChessRoom $room, ChessMatch|PoolMatch|XiangqiMatch $match): void
    {
        if ($match instanceof PoolMatch && ($frames = $match->framesAfter($match->version() - 1)) !== []) {
            DB::afterCommit(fn () => Cache::put('pool:motion:'.$match->id.':'.$match->version(), $frames, 15));
        }
        $room->match = $match->store();
        $room->save();
        $this->wallet->finishRoom($room, $match);
    }

    private function newMatch(): ChessMatch|PoolMatch|XiangqiMatch
    {
        $id = (string) Str::uuid();

        return match (static::GAME) {
            'pool' => new PoolMatch($id, 'online', 'w'),
            'xiangqi' => new XiangqiMatch($id, 'online', 'w'),
            default => new ChessMatch($id, 'online', 'w'),
        };
    }

    /** @return Builder<ChessRoom> */
    private function roomQuery(): Builder
    {
        return ChessRoom::query()->where('game_type', static::GAME);
    }

    private function roomRoute(string $action): string
    {
        return 'games.'.static::GAME.'.rooms.'.$action;
    }

    /** @return array<string, string> */
    private function roomEndpoints(string $code): array
    {
        $endpoints = [];
        foreach (['resign', 'sync', 'close', 'rematch', 'ready', 'leave', ...static::ACTIONS] as $action) {
            $endpoints[$action] = route($this->roomRoute($action), $code, absolute: false);
        }

        return $endpoints;
    }

    private function player(Request $request): string
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return 'user:'.$user->getAuthIdentifier();
    }

    protected function room(string $code, bool $lock = false): ChessRoom
    {
        $query = $this->roomQuery()->where('code', $code);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    protected function memberColor(Request $request, ChessRoom $room): string
    {
        $color = $room->color($this->player($request));
        abort_if($color === null, 403);

        return $color;
    }

    /**
     * @return array{code: string, name: string, public: bool, status: string, href: string, stake: int, rematch: ?RematchOffer,
     *     rematchRevision: string, ready: array{w: bool, b: bool}, waitingUntil: ?string, timedOut: bool}
     */
    private function roomDetails(ChessRoom $room, string $status): array
    {
        return [
            'code' => $room->code, 'name' => $room->name, 'public' => $room->is_public, 'status' => $status,
            'href' => route($this->roomRoute('show'), $room->code, absolute: false),
            'stake' => $room->vietcoin_stake,
            'rematch' => $room->rematch,
            'rematchRevision' => $room->rematchRevision(),
            'ready' => $status === 'ready' ? $room->readiness() : ['w' => false, 'b' => false],
            'waitingUntil' => $room->waitingUntil()?->toIso8601String(),
            'timedOut' => $room->waitingTimedOut(),
        ];
    }

    /** @return array<string, list<string>> */
    protected function revisionRules(): array
    {
        return ['id' => ['required', 'uuid'], 'version' => ['required', 'integer:strict', 'min:0']];
    }

    protected function gameResponse(ChessRoom $room, ChessMatch|PoolMatch|XiangqiMatch $match, string $color, int $afterPly, string $status, int $httpStatus = 200): JsonResponse
    {
        $frames = $match->framesAfter(max(0, $afterPly));
        if ($match instanceof PoolMatch && $frames === [] && $match->version() > $afterPly) {
            $frames = Cache::get('pool:motion:'.$match->id.':'.$match->version(), []);
        }

        return response()->json([
            'room' => $this->roomDetails($room, $status),
            'game' => $match->snapshot($color, $status === 'playing'),
            'frames' => $frames,
            ...$this->wallet->playProps(request(), $match->id),
            'message' => $httpStatus === 409 ? 'Ván đấu vừa thay đổi. Đã tải trạng thái mới.' : null,
        ], $httpStatus, ['Cache-Control' => 'no-store']);
    }
}

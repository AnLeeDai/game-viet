<?php

namespace App\Http\Controllers;

use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Pool\PoolComputer;
use App\Pool\PoolMatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * @phpstan-import-type StoredMatch from PoolMatch
 */
class PoolController extends Controller
{
    public function __construct(private readonly Vietcoin $wallet) {}

    public function show(Request $request): Response
    {
        $previous = $this->current($request);
        $match = new PoolMatch((string) Str::uuid(), 'computer', 'w');
        $this->wallet->startSolo($request, 'pool', $match->id, $previous?->id, 'computer', 0);
        $request->session()->put([
            'pool.match' => $match->store(),
            'pool.preview' => $match->id,
        ]);
        $request->session()->forget('pool.configuredMatch');

        return Inertia::render('pool', [
            'game' => $match->snapshot(ready: false),
            ...$this->wallet->playProps($request, null),
            'needsStakeChoice' => true,
            'csrfToken' => $request->session()->token(),
            'endpoints' => [
                'start' => route('games.pool.start', absolute: false),
                'shot' => route('games.pool.shot', absolute: false),
                'resign' => route('games.pool.resign', absolute: false),
                'computer' => route('games.pool.computer', absolute: false),
            ],
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['local', 'computer'])],
            'color' => ['required', Rule::in(['w', 'b'])],
            'stake' => Vietcoin::stakeRules(),
        ]);
        $previous = $this->current($request);
        $stake = $data['stake'] ?? 0;
        $id = (string) Str::uuid();
        $botId = VietcoinAccountant::duelSeat('pool', $id, $stake, $previous?->id, $previous?->botId);
        $match = new PoolMatch($id, $data['mode'], $data['color'], botId: $botId);

        $this->wallet->startSolo($request, 'pool', $match->id, $previous?->id, $data['mode'], $stake, $botId);
        $request->session()->forget('pool.preview');

        return $this->save($request, $match, 0);
    }

    public function shot(Request $request): JsonResponse
    {
        $shot = self::validateShot($request, self::revisionRules());
        $match = $this->current($request);
        if ($match === null || $match->id !== $shot['id'] || $match->version() !== $shot['version']) {
            return $this->stale($match);
        }
        Vietcoin::confirmSolo($request, 'pool', $match->id);

        if (! $match->canShoot($match->store()['playerColor'])) {
            throw ValidationException::withMessages(['shot' => 'Chưa đến lượt bạn đánh.']);
        }
        if (! $match->shoot($shot)) {
            throw ValidationException::withMessages(['shot' => 'Chọn vị trí trống trên bàn để đặt bi cái.']);
        }

        return $this->save($request, $match, $shot['version']);
    }

    public function computer(Request $request): JsonResponse
    {
        $data = $request->validate(self::revisionRules());
        $match = $this->current($request);
        if ($match === null || $match->id !== $data['id'] || $match->version() !== $data['version']) {
            return $this->stale($match);
        }
        Vietcoin::confirmSolo($request, 'pool', $match->id);
        if (! $match->computerTurn()) {
            throw ValidationException::withMessages(['shot' => 'Chưa đến lượt máy.']);
        }
        $match->shoot(PoolComputer::choose($match));

        return $this->save($request, $match, $data['version']);
    }

    public function resign(Request $request): JsonResponse
    {
        $data = $request->validate(self::revisionRules());
        $match = $this->current($request);
        if ($match === null || $match->id !== $data['id'] || $match->version() !== $data['version']) {
            return $this->stale($match);
        }
        Vietcoin::confirmSolo($request, 'pool', $match->id);
        if ($match->statusAtCurrentPosition() !== 'playing') {
            throw ValidationException::withMessages(['shot' => 'Ván đấu đã kết thúc.']);
        }
        $state = $match->store();
        $match->resign($state['mode'] === 'local' ? $state['turn'] : $state['playerColor']);

        return $this->save($request, $match, $data['version']);
    }

    /**
     * @param  array<string, list<string>>  $revision
     * @return array{id: string, version: int, angle: float, power: float, x: ?float, y: ?float}
     */
    public static function validateShot(Request $request, array $revision): array
    {
        $shot = $request->validate([
            ...$revision,
            'angle' => ['required', 'numeric', 'between:-360,360'],
            'power' => ['required', 'numeric', 'between:1,100'],
            'x' => ['nullable', 'required_with:y', 'numeric', 'between:0,1000'],
            'y' => ['nullable', 'required_with:x', 'numeric', 'between:0,500'],
        ]);

        foreach (['angle', 'power', 'x', 'y'] as $field) {
            if (isset($shot[$field]) && ! is_finite((float) $shot[$field])) {
                throw ValidationException::withMessages([$field => 'Giá trị cú đánh không hợp lệ.']);
            }
        }

        return [
            'id' => $shot['id'],
            'version' => $shot['version'],
            'angle' => (float) $shot['angle'],
            'power' => (float) $shot['power'],
            'x' => isset($shot['x']) ? (float) $shot['x'] : null,
            'y' => isset($shot['y']) ? (float) $shot['y'] : null,
        ];
    }

    /** @return array<string, list<string>> */
    private static function revisionRules(): array
    {
        return ['id' => ['required', 'uuid'], 'version' => ['required', 'integer:strict', 'min:0']];
    }

    private function current(Request $request): ?PoolMatch
    {
        /** @var ?StoredMatch $state */
        $state = $request->session()->get('pool.match');

        return $state === null ? null : PoolMatch::restore($state);
    }

    private function save(Request $request, PoolMatch $match, int $after): JsonResponse
    {
        $snapshot = $match->snapshot();
        $this->wallet->finishSolo($request, 'pool', $snapshot);
        $request->session()->put('pool.match', $match->store());

        return response()->json([
            'game' => $snapshot, 'frames' => $match->framesAfter($after),
            ...$this->wallet->playProps($request, $match->id),
        ]);
    }

    private function stale(?PoolMatch $match): JsonResponse
    {
        return response()->json([
            'game' => $match?->snapshot(), 'frames' => [],
            ...($match === null ? [] : $this->wallet->playProps(request(), $match->id)),
            'message' => 'Ván đấu vừa thay đổi. Hãy thử lại hoặc tải lại trang.',
        ], 409);
    }
}

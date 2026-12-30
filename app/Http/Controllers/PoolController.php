<?php

namespace App\Http\Controllers;

use App\Arcade\Vietcoin;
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
        $match = $this->current($request);
        if ($match === null || $match->statusAtCurrentPosition() !== 'playing') {
            $match = new PoolMatch((string) Str::uuid(), 'computer', 'w');
        }

        $request->session()->put('pool.match', $match->store(keepMotion: false));
        $awaitingStart = $match->version() === 0 && $request->session()->get('pool.configuredMatch') !== $match->id;
        if ($awaitingStart) {
            $request->session()->put('pool.preview', $match->id);
        }

        return Inertia::render('pool', [
            'game' => $match->snapshot(ready: ! $awaitingStart),
            ...$this->wallet->playProps($request, $match->id),
            'needsStakeChoice' => $awaitingStart,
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
        $match = new PoolMatch((string) Str::uuid(), $data['mode'], $data['color']);

        $this->wallet->startSolo($request, 'pool', $match->id, $this->current($request)?->id, $data['mode'], $data['stake'] ?? 0);
        $request->session()->forget('pool.preview');
        $request->session()->put('pool.configuredMatch', $match->id);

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
        $this->wallet->finishSolo($request, 'pool', $match);
        $request->session()->put('pool.match', $match->store(keepMotion: false));

        return response()->json([
            'game' => $match->snapshot(), 'frames' => $match->framesAfter($after),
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

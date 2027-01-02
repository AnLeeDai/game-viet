<?php

namespace App\Http\Controllers;

use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Xiangqi\XiangqiComputer;
use App\Xiangqi\XiangqiMatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * @phpstan-import-type StoredMatch from XiangqiMatch
 * @phpstan-import-type LegacyMatch from XiangqiMatch
 */
class XiangqiController extends Controller
{
    public function __construct(private readonly Vietcoin $wallet) {}

    public function show(Request $request): Response
    {
        $previous = $this->current($request);
        $match = new XiangqiMatch((string) Str::uuid(), 'computer', 'w');
        $this->wallet->startSolo($request, 'xiangqi', $match->id, $previous?->id, 'computer', 0);
        $request->session()->put([
            'xiangqi.match' => $match->store(),
            'xiangqi.preview' => $match->id,
        ]);
        $request->session()->forget('xiangqi.configuredMatch');

        return Inertia::render('xiangqi', [
            'game' => $match->snapshot(ready: false),
            ...$this->wallet->playProps($request, null),
            'needsStakeChoice' => true,
            'csrfToken' => $request->session()->token(),
            'endpoints' => [
                'start' => route('games.xiangqi.start', absolute: false),
                'move' => route('games.xiangqi.move', absolute: false),
                'resign' => route('games.xiangqi.resign', absolute: false),
            ],
        ]);
    }

    public function start(Request $request, XiangqiComputer $computer): JsonResponse
    {
        /** @var array{mode: string, color: string, stake?: int} $settings */
        $settings = $request->validate([
            'mode' => ['required', Rule::in(['computer', 'local'])],
            'color' => ['required', Rule::in(['w', 'b'])],
            'stake' => Vietcoin::stakeRules(),
        ]);
        $previous = $this->current($request);
        $stake = $settings['stake'] ?? 0;
        $id = (string) Str::uuid();
        $botId = VietcoinAccountant::duelSeat('xiangqi', $id, $stake, $previous?->id, $previous?->botId);
        $match = new XiangqiMatch($id, $settings['mode'], $settings['color'], botId: $botId);
        $computer->takeTurn($match);
        $this->wallet->startSolo($request, 'xiangqi', $match->id, $previous?->id, $settings['mode'], $stake, $botId);
        $request->session()->forget('xiangqi.preview');
        $request->session()->put('xiangqi.match', $match->store());

        return $this->response($match, 0);
    }

    public function move(Request $request, XiangqiComputer $computer): JsonResponse
    {
        /** @var array{id: string, version: int, from: string, to: string} $move */
        $move = $request->validate([
            ...$this->revisionRules(),
            'from' => ['required', 'regex:/^[a-i][0-9]$/D'],
            'to' => ['required', 'regex:/^[a-i][0-9]$/D'],
        ]);
        $match = $this->current($request);
        if ($match === null || $match->id !== $move['id'] || $match->version() !== $move['version']) {
            return $this->stale($match);
        }
        Vietcoin::confirmSolo($request, 'xiangqi', $match->id);

        if ($match->statusAtCurrentPosition() !== 'playing' || $match->computerTurn()) {
            throw ValidationException::withMessages(['move' => 'Bạn chưa thể đi cờ ở lượt này.']);
        }

        $before = $match->ply();
        if (! $match->play($move['from'], $move['to'])) {
            throw ValidationException::withMessages(['move' => 'Nước đi không hợp lệ. Hãy chọn một giao điểm được đánh dấu.']);
        }

        $computer->takeTurn($match);
        $request->session()->put('xiangqi.match', $match->store());

        return $this->response($match, $before);
    }

    public function resign(Request $request): JsonResponse
    {
        /** @var array{id: string, version: int} $revision */
        $revision = $request->validate($this->revisionRules());
        $match = $this->current($request);
        if ($match === null || $match->id !== $revision['id'] || $match->version() !== $revision['version']) {
            return $this->stale($match);
        }
        Vietcoin::confirmSolo($request, 'xiangqi', $match->id);

        if ($match->statusAtCurrentPosition() !== 'playing') {
            throw ValidationException::withMessages(['move' => 'Ván cờ này đã kết thúc.']);
        }

        $match->resign($match->mode === 'local' ? $match->position()->turn : $match->playerColor);
        $request->session()->put('xiangqi.match', $match->store());

        return $this->response($match, $match->ply());
    }

    private function current(Request $request): ?XiangqiMatch
    {
        /** @var StoredMatch|LegacyMatch|null $state */
        $state = $request->session()->get('xiangqi.match');

        return isset($state['board']) || isset($state['boards']) ? XiangqiMatch::restore($state) : null;
    }

    /** @return array<string, list<string>> */
    private function revisionRules(): array
    {
        return ['id' => ['required', 'uuid'], 'version' => ['required', 'integer:strict', 'min:0']];
    }

    private function stale(?XiangqiMatch $match): JsonResponse
    {
        return response()->json([
            'message' => 'Ván cờ vừa thay đổi. Bàn cờ đã được đồng bộ.',
            'game' => $match?->snapshot(),
            ...($match === null ? [] : $this->wallet->playProps(request(), $match->id)),
        ], 409, ['Cache-Control' => 'no-store']);
    }

    private function response(XiangqiMatch $match, int $afterPly): JsonResponse
    {
        $snapshot = $match->snapshot();
        $this->wallet->finishSolo(request(), 'xiangqi', $snapshot);

        return response()->json([
            'game' => $snapshot,
            'frames' => $match->framesAfter($afterPly),
            ...$this->wallet->playProps(request(), $match->id),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}

<?php

namespace App\Http\Controllers;

use App\Arcade\Vietcoin;
use App\Chess\ChessComputer;
use App\Chess\ChessMatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * @phpstan-import-type StoredMatch from ChessMatch
 * @phpstan-import-type LegacyMatch from ChessMatch
 */
class ChessController extends Controller
{
    public function __construct(private readonly Vietcoin $wallet) {}

    public function show(Request $request): Response
    {
        $match = $this->current($request);
        if ($match === null || $match->statusAtCurrentPosition() !== 'playing') {
            $match = new ChessMatch((string) Str::uuid(), 'computer', 'w');
        }

        $request->session()->put('chess.match', $match->store());
        $awaitingStart = $match->version() === 0 && $request->session()->get('chess.configuredMatch') !== $match->id;
        if ($awaitingStart) {
            $request->session()->put('chess.preview', $match->id);
        }

        return Inertia::render('chess', [
            'game' => $match->snapshot(ready: ! $awaitingStart),
            ...$this->wallet->playProps($request, $match->id),
            'needsStakeChoice' => $awaitingStart,
            'csrfToken' => $request->session()->token(),
            'endpoints' => [
                'start' => route('games.chess.start', absolute: false),
                'move' => route('games.chess.move', absolute: false),
                'resign' => route('games.chess.resign', absolute: false),
            ],
        ]);
    }

    public function start(Request $request, ChessComputer $computer): JsonResponse
    {
        /** @var array{mode: string, color: string, stake?: int} $settings */
        $settings = $request->validate([
            'mode' => ['required', Rule::in(['computer', 'local'])],
            'color' => ['required', Rule::in(['w', 'b'])],
            'stake' => Vietcoin::stakeRules(),
        ]);
        $match = new ChessMatch((string) Str::uuid(), $settings['mode'], $settings['color']);
        $this->computerMove($match, $computer);
        $this->wallet->startSolo($request, 'chess', $match->id, $this->current($request)?->id, $settings['mode'], $settings['stake'] ?? 0);
        $request->session()->forget('chess.preview');
        $request->session()->put('chess.configuredMatch', $match->id);
        $request->session()->put('chess.match', $match->store());

        return $this->response($match, 0);
    }

    public function move(Request $request, ChessComputer $computer): JsonResponse
    {
        /** @var array{id: string, version: int, from: string, to: string, promotion?: ?string} $move */
        $move = $request->validate([
            ...$this->revisionRules(),
            'from' => ['required', 'regex:/^[a-h][1-8]$/D'],
            'to' => ['required', 'regex:/^[a-h][1-8]$/D'],
            'promotion' => ['nullable', Rule::in(['q', 'r', 'b', 'n'])],
        ]);
        $match = $this->current($request);
        if ($match === null || $match->id !== $move['id'] || $match->version() !== $move['version']) {
            return $this->stale($match);
        }
        Vietcoin::confirmSolo($request, 'chess', $match->id);

        $position = $match->position();
        if ($match->status($position) !== 'playing' || $match->computerTurn($position)) {
            throw ValidationException::withMessages(['move' => 'Bạn chưa thể đi cờ ở lượt này.']);
        }

        $before = $match->ply();
        if (! $match->play($position, [
            'from' => $move['from'],
            'to' => $move['to'],
            'promotion' => $move['promotion'] ?? null,
        ])) {
            throw ValidationException::withMessages(['move' => 'Nước đi không hợp lệ. Hãy chọn một ô được đánh dấu.']);
        }

        $this->computerMove($match, $computer);
        $request->session()->put('chess.match', $match->store());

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
        Vietcoin::confirmSolo($request, 'chess', $match->id);

        $position = $match->position();
        if ($match->status($position) !== 'playing') {
            throw ValidationException::withMessages(['move' => 'Ván cờ này đã kết thúc.']);
        }

        $match->resign($position);
        $request->session()->put('chess.match', $match->store());

        return $this->response($match, $match->ply());
    }

    private function current(Request $request): ?ChessMatch
    {
        /** @var StoredMatch|LegacyMatch|null $state */
        $state = $request->session()->get('chess.match');

        return isset($state['fen']) || isset($state['positions']) ? ChessMatch::restore($state) : null;
    }

    /** @return array<string, list<string>> */
    private function revisionRules(): array
    {
        return ['id' => ['required', 'uuid'], 'version' => ['required', 'integer:strict', 'min:0']];
    }

    private function stale(?ChessMatch $match): JsonResponse
    {
        return response()->json([
            'message' => 'Ván cờ vừa thay đổi. Bàn cờ đã được đồng bộ.',
            'game' => $match?->snapshot(),
            ...($match === null ? [] : $this->wallet->playProps(request(), $match->id)),
        ], 409, ['Cache-Control' => 'no-store']);
    }

    private function response(ChessMatch $match, int $afterPly): JsonResponse
    {
        $this->wallet->finishSolo(request(), 'chess', $match);

        return response()->json([
            'game' => $match->snapshot(),
            'frames' => $match->framesAfter($afterPly),
            ...$this->wallet->playProps(request(), $match->id),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    private function computerMove(ChessMatch $match, ChessComputer $computer): void
    {
        $position = $match->position();
        if (! $match->computerTurn($position) || $match->status($position) !== 'playing') {
            return;
        }

        $move = $computer->choose($match, $position);
        if ($move === null || ! $match->play($position, ['from' => $move->from, 'to' => $move->to, 'promotion' => $move->promotion])) {
            throw new RuntimeException('The chess computer did not return a legal move.');
        }
    }
}

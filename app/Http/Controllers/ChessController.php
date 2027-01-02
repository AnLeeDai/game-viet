<?php

namespace App\Http\Controllers;

use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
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
        $previous = $this->current($request);
        $match = new ChessMatch((string) Str::uuid(), 'computer', 'w');
        $this->wallet->startSolo($request, 'chess', $match->id, $previous?->id, 'computer', 0);
        $request->session()->put([
            'chess.match' => $match->store(),
            'chess.preview' => $match->id,
        ]);
        $request->session()->forget('chess.configuredMatch');

        return Inertia::render('chess', [
            'game' => $match->snapshot(ready: false),
            ...$this->wallet->playProps($request, null),
            'needsStakeChoice' => true,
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
        $previous = $this->current($request);
        $stake = $settings['stake'] ?? 0;
        $id = (string) Str::uuid();
        $botId = VietcoinAccountant::duelSeat('chess', $id, $stake, $previous?->id, $previous?->botId);
        $match = new ChessMatch($id, $settings['mode'], $settings['color'], botId: $botId);
        $this->computerMove($match, $computer);
        $this->wallet->startSolo($request, 'chess', $match->id, $previous?->id, $settings['mode'], $stake, $botId);
        $request->session()->forget('chess.preview');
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
        $snapshot = $match->snapshot();
        $this->wallet->finishSolo(request(), 'chess', $snapshot);

        return response()->json([
            'game' => $snapshot,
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

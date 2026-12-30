<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ChessRoomController extends ArcadeRoomController
{
    protected const GAME = 'chess';

    protected const ACTIONS = ['move'];

    public function move(Request $request, string $code): JsonResponse
    {
        /** @var array{id: string, version: int, from: string, to: string, promotion?: ?string} $move */
        $move = $request->validate([
            ...$this->revisionRules(),
            'from' => ['required', 'regex:/^[a-h][1-8]$/D'],
            'to' => ['required', 'regex:/^[a-h][1-8]$/D'],
            'promotion' => ['nullable', Rule::in(['q', 'r', 'b', 'n'])],
        ]);

        return DB::transaction(function () use ($request, $code, $move) {
            $room = $this->room($code, lock: true);
            $color = $this->memberColor($request, $room);
            $match = $room->chessMatch();
            $status = $room->status($match);
            $before = $match->ply();
            if ($match->id !== $move['id'] || $match->version() !== $move['version']) {
                return $this->gameResponse($room, $match, $color, $before, $status, 409);
            }

            $position = $match->position();
            if ($status !== 'playing' || $position->turn !== $color) {
                throw ValidationException::withMessages(['move' => 'Bạn chưa thể đi cờ ở lượt này.']);
            }
            if (! $match->play($position, [
                'from' => $move['from'], 'to' => $move['to'], 'promotion' => $move['promotion'] ?? null,
            ])) {
                throw ValidationException::withMessages(['move' => 'Nước đi không hợp lệ.']);
            }
            $this->saveResult($room, $match);

            return $this->gameResponse($room, $match, $color, $before, $room->status($match));
        }, 3);
    }
}

<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class XiangqiRoomController extends ArcadeRoomController
{
    protected const GAME = 'xiangqi';

    protected const ACTIONS = ['move'];

    public function move(Request $request, string $code): JsonResponse
    {
        /** @var array{id: string, version: int, from: string, to: string} $move */
        $move = $request->validate([
            ...$this->revisionRules(),
            'from' => ['required', 'regex:/^[a-i][0-9]$/D'],
            'to' => ['required', 'regex:/^[a-i][0-9]$/D'],
        ]);

        return DB::transaction(function () use ($request, $code, $move) {
            $room = $this->room($code, lock: true);
            $color = $this->memberColor($request, $room);
            $match = $room->xiangqiMatch();
            $status = $room->status($match);
            $before = $match->ply();
            if ($match->id !== $move['id'] || $match->version() !== $move['version']) {
                return $this->gameResponse($room, $match, $color, $before, $status, 409);
            }

            $position = $match->position();
            if ($status !== 'playing' || $position->turn !== $color) {
                throw ValidationException::withMessages(['move' => 'Bạn chưa thể đi cờ ở lượt này.']);
            }
            if (! $match->play($move['from'], $move['to'])) {
                throw ValidationException::withMessages(['move' => 'Nước đi không hợp lệ.']);
            }
            $this->saveResult($room, $match);

            return $this->gameResponse($room, $match, $color, $before, $room->status($match));
        }, 3);
    }
}

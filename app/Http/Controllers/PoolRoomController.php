<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PoolRoomController extends ArcadeRoomController
{
    protected const GAME = 'pool';

    protected const ACTIONS = ['shot'];

    public function shot(Request $request, string $code): JsonResponse
    {
        $shot = PoolController::validateShot($request, $this->revisionRules());

        return DB::transaction(function () use ($request, $code, $shot) {
            $room = $this->room($code, lock: true);
            $seat = $this->memberColor($request, $room);
            $match = $room->poolMatch();
            $status = $room->status($match);
            $before = $match->version();

            if ($match->id !== $shot['id'] || $before !== $shot['version']) {
                return $this->gameResponse($room, $match, $seat, $before, $status, 409);
            }
            if ($status !== 'playing' || ! $match->canShoot($seat)) {
                throw ValidationException::withMessages(['shot' => 'Chưa đến lượt bạn đánh.']);
            }
            if (! $match->shoot($shot)) {
                throw ValidationException::withMessages(['shot' => 'Chọn vị trí trống trên bàn để đặt bi cái.']);
            }
            $this->saveResult($room, $match);

            return $this->gameResponse($room, $match, $seat, $before, $room->status($match));
        }, 3);
    }
}

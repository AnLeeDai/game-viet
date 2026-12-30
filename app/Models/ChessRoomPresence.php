<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $player
 * @property CarbonImmutable $expires_at
 * @property bool $departing
 */
class ChessRoomPresence extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'player', 'expires_at', 'departing'];

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'departing' => 'boolean'];
    }
}

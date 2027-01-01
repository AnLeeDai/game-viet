<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $game
 * @property bool $bot_funded
 * @property ?string $bot_id
 * @property int|null $room_id
 * @property int|null $first_user_id
 * @property int|null $second_user_id
 * @property int|null $winner_id
 * @property int $amount
 * @property string $status
 * @property CarbonImmutable|null $expires_at
 */
class VietcoinWager extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'game', 'room_id', 'first_user_id', 'second_user_id',
        'winner_id', 'amount', 'status', 'expires_at', 'bot_id', 'bot_funded',
    ];

    protected function casts(): array
    {
        return ['bot_funded' => 'boolean', 'expires_at' => 'immutable_datetime'];
    }
}

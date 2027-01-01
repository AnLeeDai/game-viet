<?php

namespace App\Models;

use App\Lieng\Hand;
use App\Phom\Hand as PhomHand;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-import-type State from Hand
 * @phpstan-import-type State from PhomHand as PhomState
 *
 * @property string $game
 * @property bool $bot_funded
 * @property string $match_id
 * @property ?int $user_id
 * @property ?int $room_id
 * @property ?int $winner_id
 * @property int $reserved
 * @property int $bot_count
 * @property list<string>|null $bot_ids
 * @property string|null $winner_bot_id
 * @property int $committed
 * @property int $payout
 * @property string $status
 * @property ?CarbonImmutable $expires_at
 * @property State|PhomState|null $solo_hand
 */
final class LiengWager extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['bot_funded' => 'boolean', 'reserved' => 'integer', 'committed' => 'integer', 'payout' => 'integer', 'expires_at' => 'immutable_datetime', 'solo_hand' => 'array', 'bot_ids' => 'array'];
    }
}

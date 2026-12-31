<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $event_key
 * @property string $kind
 * @property string|null $game
 * @property string|null $transfer_id
 * @property-read VietcoinTransfer|null $transfer
 * @property int $delta
 * @property int $balance_after
 * @property Carbon|null $created_at
 * @property array{name: string, userId: ?int, accountNumber: ?string, botId?: string}|null $counterparty
 */
class VietcoinEntry extends Model
{
    protected $fillable = ['user_id', 'event_key', 'kind', 'game', 'delta', 'balance_after', 'transfer_id'];

    protected function casts(): array
    {
        return ['counterparty' => 'array'];
    }

    /** @return BelongsTo<VietcoinTransfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(VietcoinTransfer::class);
    }
}

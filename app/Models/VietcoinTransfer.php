<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $request_id
 * @property int $sender_id
 * @property string $sender_name
 * @property string $sender_account
 * @property int $recipient_id
 * @property string $recipient_name
 * @property string $recipient_account
 * @property int $amount
 * @property string|null $note
 */
final class VietcoinTransfer extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'request_id', 'sender_id', 'sender_name', 'sender_account',
        'recipient_id', 'recipient_name', 'recipient_account', 'amount', 'note',
    ];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}

<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property ?int $room_id
 * @property ?int $lender_id
 * @property ?int $borrower_id
 * @property string $lender_name
 * @property string $borrower_name
 * @property string $room_code
 * @property int $amount
 * @property ?int $shortfall
 * @property string $status
 * @property ?string $disbursement_id
 * @property ?string $repayment_id
 * @property CarbonImmutable $expires_at
 */
final class LiengLoan extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    public function matchesShortfall(int $missing): bool
    {
        return $missing > 0 && ($this->shortfall ?? $this->amount) === $missing;
    }

    protected function casts(): array
    {
        return ['amount' => 'integer', 'shortfall' => 'integer', 'expires_at' => 'immutable_datetime'];
    }
}

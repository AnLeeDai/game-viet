<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * @property string $number
 * @property int|null $user_id
 */
final class VietcoinAccount extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'number';

    protected $keyType = 'string';

    public static function numberFor(int $userId): string
    {
        $account = self::query()->where('user_id', $userId)->value('number');
        if ($account !== null) {
            return $account;
        }

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $number = (string) random_int(100_000_000_000, 999_999_999_999);
            if (self::query()->insertOrIgnore(['number' => $number, 'user_id' => $userId]) === 1) {
                return $number;
            }
            // A concurrent allocator may already have assigned this user a number.
            $account = self::query()->where('user_id', $userId)->lockForUpdate()->value('number');
            if ($account !== null) {
                return $account;
            }
        }

        throw new RuntimeException('Unable to assign a Vietcoin account number.');
    }
}

<?php

namespace Database\Seeders;

use App\Actions\Teams\CreateTeam;
use App\Arcade\Vietcoin;
use App\Models\User;
use App\Models\VietcoinEntry;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

final class AdminSeeder extends Seeder
{
    public function run(CreateTeam $teams): void
    {
        // Read only at bootstrap so the password never enters Laravel's config cache.
        $name = trim((string) getenv('ADMIN_USERNAME'));
        $email = Str::lower(trim((string) getenv('ADMIN_EMAIL')));
        $password = (string) getenv('ADMIN_PASSWORD');

        DB::transaction(function () use ($name, $email, $password, $teams): void {
            DB::statement('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
            if (User::query()->where('is_admin', true)->exists()) {
                return;
            }
            if ($name === '' && $email === '' && $password === '') {
                $this->command?->warn('Admin not configured. Paid bot games require ADMIN_USERNAME, ADMIN_EMAIL and ADMIN_PASSWORD.');

                return;
            }
            if (! preg_match('/^[a-z0-9_.-]{3,64}$/iD', $name) || ! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) {
                throw new RuntimeException('Invalid ADMIN_USERNAME, ADMIN_EMAIL or ADMIN_PASSWORD (minimum 12 characters).');
            }
            if (User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
                throw new RuntimeException('Admin email already belongs to a regular user. No privileges were changed.');
            }
            $admin = User::forceCreate([
                'name' => $name, 'email' => $email, 'password' => Hash::make($password),
                'email_verified_at' => now(), 'is_admin' => true,
                'vietcoin_balance' => Vietcoin::ADMIN_OPENING_BALANCE,
            ]);
            $teams->handle($admin, $name."'s Team", isPersonal: true);
            VietcoinEntry::query()->create([
                'user_id' => $admin->id, 'event_key' => 'opening:admin', 'kind' => 'opening',
                'delta' => Vietcoin::ADMIN_OPENING_BALANCE, 'balance_after' => Vietcoin::ADMIN_OPENING_BALANCE,
            ]);
        }, 3);
    }
}

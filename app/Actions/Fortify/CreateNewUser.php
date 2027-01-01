<?php

namespace App\Actions\Fortify;

use App\Actions\Teams\CreateTeam;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(private CreateTeam $createTeam)
    {
        //
    }

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        if (RateLimiter::increment('welcome:'.request()->ip(), 600) > 5) {
            throw ValidationException::withMessages(['email' => 'Quá nhiều tài khoản được tạo từ mạng này. Vui lòng thử lại sau 10 phút.']);
        }

        return DB::transaction(function () use ($input) {
            $user = new User([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);
            $user->vietcoin_balance = 0;
            $user->save();
            VietcoinAccountant::post($user, 'welcome:'.$user->id, 'welcome', null, Vietcoin::OPENING_BALANCE, checkDebt: false);

            $this->createTeam->handle($user, $user->name."'s Team", isPersonal: true);

            return $user;
        });
    }
}

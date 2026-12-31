<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page->where('welcomeAmount', 10_000_000));
});

test('new passwords require twelve characters including a letter and a number', function (string $password) {
    $this->post(route('register.store'), [
        'name' => 'Test', 'email' => 'test@example.test', 'password' => $password, 'password_confirmation' => $password,
    ])->assertSessionHasErrors('password');
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('vietcoin_entries', 0);
})->with(['abc12345678', 'abcdefghijkl', '123456789012']);

test('registration screen includes team invitation context', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Laravel Team']);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this->get(route('register', ['invitation' => $invitation->code]));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('auth/register')
        ->where('teamInvitation.code', $invitation->code)
        ->where('teamInvitation.teamName', 'Laravel Team'),
    );
});

test('new users can register and sign in again with the configured email policy', function () {
    Notification::fake();

    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'Test@Example.com',
        'password' => 'khoinghiep12',
        'password_confirmation' => 'khoinghiep12',
        'vietcoin_balance' => 999999999,
        'is_admin' => true,
    ]);

    $user = User::where('email', 'test@example.com')->firstOrFail();
    expect($user->email)->toBe('test@example.com');
    expect($user->vietcoin_balance)->toBe(10_000_000)->and($user->is_admin)->toBeFalse();
    $this->assertDatabaseHas('vietcoin_entries', [
        'user_id' => $user->id, 'kind' => 'welcome', 'delta' => 10_000_000, 'balance_after' => 10_000_000,
    ]);
    expect(Hash::check('khoinghiep12', $user->password))->toBeTrue();
    $this->assertAuthenticatedAs($user);
    $response->assertRedirect(route('dashboard'));

    if (Features::enabled(Features::emailVerification())) {
        $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));
        Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user) {
            $this->get($notification->toMail($user)->actionUrl)->assertRedirect(route('dashboard'));

            return true;
        });
        expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    } else {
        Notification::assertNothingSent();
        expect($user->fresh()->email_verified_at)->toBeNull();
        $this->get('/email/verify')->assertNotFound();
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->where('verification', null));
        $this->get(route('appearance.edit'))->assertOk();
        $this->get(route('vietcoin.index'))->assertOk();
    }
    $this->post(route('logout'))->assertRedirect(route('home'));
    $this->assertGuest();

    $this->post(route('login.store'), [
        'email' => 'Test@Example.com',
        'password' => 'khoinghiep12',
        'remember' => '1',
    ])->assertRedirect(route('dashboard'))
        ->assertCookie(Auth::guard('web')->getRecallerName());

    $this->assertAuthenticatedAs($user);
    $this->get(route('dashboard'))->assertOk();
    if (! Features::enabled(Features::emailVerification())) {
        Notification::assertNothingSent();
        expect($user->refresh()->email_verified_at)->toBeNull();
        $this->get(route('games.chess.rooms.index'))->assertOk();
    }
});

test('registration rejects a duplicate email and mismatched password confirmation', function () {
    $existing = User::factory()->create();

    $this->from(route('register'))->post(route('register.store'), [
        'name' => 'Second Account',
        'email' => strtoupper($existing->email),
        'password' => 'khoinghiep12',
        'password_confirmation' => 'different-password',
    ])->assertRedirect(route('register'))
        ->assertSessionHasErrors(['email', 'password']);

    $this->assertGuest();
    $this->assertDatabaseCount('users', 1);
});

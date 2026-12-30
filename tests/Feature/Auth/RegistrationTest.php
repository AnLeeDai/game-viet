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

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk();
});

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

test('new users can register, verify their email and sign in again', function () {
    Notification::fake();

    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'Test@Example.com',
        'password' => 'registration-password',
        'password_confirmation' => 'registration-password',
    ]);

    $user = User::where('email', 'test@example.com')->firstOrFail();
    expect($user->email)->toBe('test@example.com');
    expect(Hash::check('registration-password', $user->password))->toBeTrue();
    $this->assertAuthenticatedAs($user);
    $response->assertRedirect(route('dashboard'));

    $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));

    Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user) {
        $this->get($notification->toMail($user)->actionUrl)->assertRedirect(route('dashboard'));

        return true;
    });

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->post(route('logout'))->assertRedirect(route('home'));
    $this->assertGuest();

    $this->post(route('login.store'), [
        'email' => 'Test@Example.com',
        'password' => 'registration-password',
        'remember' => '1',
    ])->assertRedirect(route('dashboard'))
        ->assertCookie(Auth::guard('web')->getRecallerName());

    $this->assertAuthenticatedAs($user);
    $this->get(route('dashboard'))->assertOk();
});

test('registration rejects a duplicate email and mismatched password confirmation', function () {
    $existing = User::factory()->create();

    $this->from(route('register'))->post(route('register.store'), [
        'name' => 'Second Account',
        'email' => strtoupper($existing->email),
        'password' => 'registration-password',
        'password_confirmation' => 'different-password',
    ])->assertRedirect(route('register'))
        ->assertSessionHasErrors(['email', 'password']);

    $this->assertGuest();
    $this->assertDatabaseCount('users', 1);
});

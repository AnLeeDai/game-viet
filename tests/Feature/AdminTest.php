<?php

use App\Arcade\Vietcoin;
use App\Models\User;
use App\Models\VietcoinAccount;
use App\Models\VietcoinEntry;
use Database\Seeders\AdminSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->adminEnvironment = [
        'ADMIN_USERNAME' => 'ArcadeManager',
        'ADMIN_EMAIL' => 'manager@example.test',
        'ADMIN_PASSWORD' => Str::random(30),
    ];
    foreach ($this->adminEnvironment as $key => $value) {
        $this->oldAdminEnv[$key] = getenv($key);
        putenv("$key=$value");
    }
});

afterEach(function () {
    foreach ($this->oldAdminEnv as $key => $value) {
        putenv($value === false ? $key : "$key=$value");
    }
});

test('deploy bootstraps one private admin and never resets a spent balance or password', function () {
    $this->seed(AdminSeeder::class);
    $admin = User::where('is_admin', true)->sole();
    expect($admin->name)->toBe($this->adminEnvironment['ADMIN_USERNAME'])
        ->and($admin->email)->toBe($this->adminEnvironment['ADMIN_EMAIL'])
        ->and($admin->hasVerifiedEmail())->toBeTrue()
        ->and($admin->currentTeam)->not->toBeNull()
        ->and($admin->vietcoin_balance)->toBe(10_000_000_000)
        ->and(Hash::check($this->adminEnvironment['ADMIN_PASSWORD'], $admin->password))->toBeTrue()
        ->and($admin->toArray())->not->toHaveKeys(['password', 'remember_token', 'vietcoin_balance']);
    $account = VietcoinAccount::where('user_id', $admin->id)->sole()->number;
    $admin->vietcoin_balance = 852;
    $admin->password = $password = Str::random(20);
    $admin->save();
    $this->seed(AdminSeeder::class);
    expect(User::where('is_admin', true)->count())->toBe(1)
        ->and($admin->refresh()->vietcoin_balance)->toBe(852)
        ->and(Hash::check($password, $admin->password))->toBeTrue()
        ->and(VietcoinAccount::numberFor($admin->id))->toBe($account)
        ->and(VietcoinEntry::where('kind', 'opening')->sole()->delta)->toBe(10_000_000_000);
});

test('seed does not promote an existing player or create a default login without configuration', function () {
    foreach (array_keys($this->adminEnvironment) as $key) {
        putenv($key);
    }
    $this->seed(AdminSeeder::class);
    $this->assertDatabaseCount('users', 0);
    foreach ($this->adminEnvironment as $key => $value) {
        putenv("$key=$value");
    }
    $user = User::factory()->create(['email' => $this->adminEnvironment['ADMIN_EMAIL']]);
    expect(fn () => app()->call([new AdminSeeder, 'run']))->toThrow(RuntimeException::class, 'Admin email already belongs');
    expect($user->refresh()->is_admin)->toBeFalse()->and($user->vietcoin_balance)->toBe(10000);
});

test('admin login accepts the seeded alias or email even if another player uses that display name', function (string $key) {
    $this->seed(AdminSeeder::class);
    $admin = User::where('is_admin', true)->sole();
    User::factory()->create(['name' => $admin->name]);
    $this->post(route('login.store'), [
        'email' => strtolower($this->adminEnvironment[$key]), 'password' => $this->adminEnvironment['ADMIN_PASSWORD'],
    ])->assertRedirect(route('admin.index'));
    $this->assertAuthenticatedAs($admin);
})->with(['ADMIN_EMAIL', 'ADMIN_USERNAME']);

test('only the admin can search private accounts, lock and unlock a player, and the admin cannot be locked', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    [$player, $other] = User::factory()->count(2)->create();
    $access = route('admin.access', $player);
    $this->get(route('admin.index'))->assertRedirect(route('login'));
    $this->actingAs($other)->get(route('admin.index'))->assertForbidden();
    $this->patchJson($access, ['blocked' => true])->assertForbidden();
    $this->actingAs($admin)->patchJson(route('admin.access', $admin), ['blocked' => true])->assertForbidden();
    $number = VietcoinAccount::numberFor($player->id);
    $this->get(route('admin.index', ['q' => $number]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin')->where('stats.total', 2)->has('players', 1)
        ->where('players.0.userId', $player->id)->where('players.0.accountNumber', $number)
        ->missing('players.0.password')->missing('players.0.remember_token'));
    DB::table('sessions')->insert(['id' => 'old-session', 'user_id' => $player->id, 'payload' => '', 'last_activity' => time()]);
    $this->from(route('admin.index'))->patch($access, ['blocked' => true])->assertRedirect(route('admin.index'));
    $this->assertDatabaseMissing('sessions', ['id' => 'old-session']);
    $this->get(route('admin.index', ['status' => 'blocked']))->assertInertia(fn (Assert $page) => $page
        ->where('stats.blocked', 1)->has('players', 1)->where('players.0.blocked', true));
    $this->actingAs($player->refresh())->getJson(route('session.account'))->assertForbidden();
    $this->assertGuest();
    $this->post(route('login.store'), ['email' => $player->email, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->actingAs($admin)->patch($access, ['blocked' => false])->assertRedirect();
    expect($player->refresh()->blocked_at)->toBeNull()->and($player->vietcoin_balance)->toBe(10000);
});

test('admin transfer uses the selected account and posts exactly once even on retry', function () {
    $this->seed(AdminSeeder::class);
    $admin = User::where('is_admin', true)->sole();
    $player = User::factory()->create();
    $input = ['account' => VietcoinAccount::numberFor($player->id), 'amount' => 45000, 'note' => 'Thưởng giải'];
    $id = $this->actingAs($admin)->postJson(route('vietcoin.transfer.preview'), $input)
        ->assertOk()->assertJsonPath('recipient.userId', $player->id)->json('requestId');
    for ($n = 0; $n < 2; $n++) {
        $this->postJson(route('vietcoin.transfer.send'), $input + ['requestId' => $id])
            ->assertOk()->assertJsonPath('walletBalance', Vietcoin::ADMIN_OPENING_BALANCE - 45000);
    }
    expect($player->refresh()->vietcoin_balance)->toBe(55000)
        ->and($admin->refresh()->vietcoin_balance)->toBe(9_999_955_000)
        ->and(VietcoinEntry::where('kind', 'transfer')->count())->toBe(2);
});

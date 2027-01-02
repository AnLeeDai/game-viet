<?php

use App\Actions\Fortify\CreateNewUser;
use App\Arcade\BotPerformance;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Models\User;
use App\Models\VietcoinAccount;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

test('six characters alone are enough to register', function (string $password) {
    $this->post(route('register.store'), [
        'name' => 'Người chơi', 'email' => 'six@example.test', 'password' => $password, 'password_confirmation' => $password,
    ])->assertSessionHasNoErrors();
    $this->assertAuthenticated();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
})->with(['123456', 'abcdef', 'đặcbệt']);

test('reserved display names cannot be registered or set after login', function (string $name) {
    $this->post(route('register.store'), [
        'name' => $name, 'email' => 'fake@example.test', 'password' => '123456', 'password_confirmation' => '123456',
    ])->assertSessionHasErrors('name');
    $this->assertDatabaseCount('vietcoin_entries', 0);
    $user = User::factory()->create();
    $this->actingAs($user)->patch(route('profile.update'), ['name' => $name, 'email' => $user->email])
        ->assertSessionHasErrors('name');
})->with(['Game Việt', 'ＧＡＭＥＶＩＥＴ', 'Sếp Adm1n', 'a.d-m i_n', 'G4M3 V13T', 'Quản trị viên', "Gаme\u{200b}Việt"]);

test('wallet totals include all posts and the database rejects a direct balance change', function () {
    $create = fn (string $name) => app(CreateNewUser::class)->create([
        'name' => $name, 'email' => "$name@example.test", 'password' => '123456', 'password_confirmation' => '123456',
    ]);
    $sender = $create('Thanh');
    $recipient = $create('Nhu');
    app(Vietcoin::class)->transfer($sender, (string) Str::uuid(), VietcoinAccount::numberFor($recipient->id), 500, null);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    expect(VietcoinAccountant::totals($recipient->id))->toBe(['incoming' => 10_000_500, 'outgoing' => 0]);
    $this->actingAs($sender)->get(route('vietcoin.index', ['direction' => 'out']))->assertInertia(fn (Assert $page) => $page->where('totals.incoming', 10_000_000)->where('totals.outgoing', 500));
    expect(fn () => DB::transaction(fn () => DB::table('users')->where('id', $sender->id)->increment('vietcoin_balance')))
        ->toThrow(QueryException::class, 'Vietcoin wallet does not match ledger');
    expect($sender->refresh()->vietcoin_balance)->toBe(9_999_500);
});

test('legacy clients cannot re-enable a three-ante limit or spend more than the wallet', function () {
    fundedSponsor();
    $user = User::factory()->create();
    $id = $this->actingAs($user)->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => 100, 'balanced' => true])
        ->assertOk()->assertJsonMissingPath('game.balanced')->assertJsonPath('game.actions.all-in', 9900)->json('game.id');
    foreach (['raise', 'all-in'] as $action) {
        $this->postJson(route('games.lieng.act'), [
            'id' => $id, 'version' => 0, 'action' => $action, 'amount' => 9901,
        ])->assertUnprocessable();
    }
    expect($user->refresh()->vietcoin_balance)->toBe(9900);
    $this->postJson(route('games.lieng.act'), ['id' => $id, 'version' => 0, 'action' => 'raise', 'amount' => 501])
        ->assertOk()->assertJsonPath('walletBalance', 9399)->assertJsonPath('game.seats.0.paid', 601);
});

test('bot adjustments are per seat and use only prior settled results', function () {
    foreach (range(1, 12) as $turn) {
        BotPerformance::record(['lieng-1' => -100, 'lieng-2' => 100], 6);
    }
    expect(BotPerformance::focus('lieng-1'))->toBeGreaterThan(0.0)
        ->and(BotPerformance::focus('lieng-2'))->toBe(0.0)
        ->and(BotPerformance::focus('pool-1'))->toBe(0.0);
    $admin = User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin)->get(route('admin.index'))->assertInertia(fn (Assert $page) => $page
        ->where('stats.bots', function ($bots) {
            $bot = collect($bots)->firstWhere('id', 'lieng-1');

            return $bot['performance']['losses'] === 12 && $bot['performance']['lossRate'] === 100;
        }));
});

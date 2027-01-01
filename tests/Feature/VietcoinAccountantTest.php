<?php

use App\Actions\Fortify\CreateNewUser;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Models\User;
use App\Models\VietcoinAccount;
use App\Models\VietcoinEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

test('an existing admin is funded once and the upgrade never resets subsequent spending', function () {
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 1_000_000_000]);
    VietcoinEntry::create([
        'user_id' => $admin->id, 'event_key' => 'opening:admin', 'kind' => 'opening',
        'delta' => 1_000_000_000, 'balance_after' => 1_000_000_000,
    ]);
    $migration = require database_path('migrations/2026_12_31_000009_increase_vietcoin_opening_balances.php');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $migration->down();
    $migration->up();
    $player = User::factory()->create();
    expect($admin->refresh()->vietcoin_balance)->toBe(10_000_000_000)
        ->and($player->refresh()->vietcoin_balance)->toBe(10_000);
    app(Vietcoin::class)->transfer($admin, (string) Str::uuid(), VietcoinAccount::numberFor($player->id), 2500, null);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $migration->down();
    $migration->up();
    expect($admin->refresh()->vietcoin_balance)->toBe(9_999_997_500)
        ->and(VietcoinEntry::where('kind', 'funding')->sole()->delta)->toBe(9_000_000_000)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
});

test('transfers stop on a mismatched wallet and the accountant detects missing or altered entries', function () {
    $sender = User::factory()->create();
    $recipient = User::factory()->create();
    $account = VietcoinAccount::numberFor($recipient->id);
    $wallet = app(Vietcoin::class);
    $audit = app(VietcoinAccountant::class);
    $wallet->transfer($sender, (string) Str::uuid(), $account, 100, null);
    expect($audit->audit()['total'])->toBe(0);

    DB::table('users')->where('id', $sender->id)->increment('vietcoin_balance');
    expect(fn () => $wallet->transfer($sender, (string) Str::uuid(), $account, 50, null))
        ->toThrow(ValidationException::class);
    $this->assertDatabaseCount('vietcoin_transfers', 1);
    $findings = $audit->audit()['findings'];
    expect($recipient->refresh()->vietcoin_balance)->toBe(10100)
        ->and(array_column($findings, 'reason'))->toBe(['balance'])
        ->and($findings[0]['difference'])->toBe(1);
    VietcoinEntry::where('user_id', $sender->id)->update(['delta' => -1]);
    VietcoinEntry::where('user_id', $recipient->id)->delete();
    expect(array_column($audit->audit()['findings'], 'reason'))->toContain('transfer', 'ledger');
});

test('held wagers and payouts reconcile across all games and discrepancies reach only the admin', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $player = User::factory()->create();
    $this->actingAs($player);
    $audit = app(VietcoinAccountant::class);
    foreach (['chess', 'pool', 'xiangqi'] as $game) {
        $id = $this->postJson(route("games.$game.start"), ['mode' => 'computer', 'color' => 'w', 'stake' => 100])
            ->assertOk()->json('game.id');
        expect($audit->audit()['findings'])->toBe([]);
        $this->postJson(route("games.$game.resign"), ['id' => $id, 'version' => 0])->assertOk();
    }
    $this->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => 100])->assertOk();
    expect($audit->audit()['findings'])->toBe([]);
    DB::table('lieng_wagers')->where('user_id', $player->id)->increment('reserved');
    $this->post(route('admin.audit'))->assertForbidden();
    $this->actingAs($admin)->from(route('admin.index'))->post(route('admin.audit'))->assertRedirect(route('admin.index'));
    $this->get(route('admin.index'))->assertInertia(fn (Assert $page) => $page->where('audit.total', 1)
        ->where('audit.findings.0.reason', 'wager')->where('audit.findings.0.userId', $player->id));
});

test('new account bonuses converging on one wallet trigger review and rapid signup is limited', function () {
    $target = User::factory()->create();
    $account = VietcoinAccount::numberFor($target->id);
    $create = fn (int $id) => app(CreateNewUser::class)->create([
        'name' => 'Khởi nghiệp', 'email' => "bonus$id@example.test",
        'password' => 'khoinghiep12', 'password_confirmation' => 'khoinghiep12',
    ]);
    foreach (range(1, 5) as $id) {
        $user = $create($id);
        if ($id <= 3) {
            app(Vietcoin::class)->transfer($user, (string) Str::uuid(), $account, 50000, null);
        }
    }
    expect(fn () => $create(6))->toThrow(ValidationException::class)
        ->and(VietcoinEntry::where('kind', 'welcome')->count())->toBe(5)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([
            ['reason' => 'cluster', 'userId' => $target->id, 'reference' => '3', 'difference' => null],
        ])->and($target->refresh()->blocked_at)->toBeNull();
});

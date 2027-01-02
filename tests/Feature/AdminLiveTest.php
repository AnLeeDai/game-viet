<?php

use App\Arcade\GameBots;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Lieng\Hand;
use App\Models\LiengWager;
use App\Models\User;
use App\Models\VietcoinAccount;
use App\Models\VietcoinEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

test('only an unblocked admin can subscribe or reload player and ledger details', function () {
    $this->getJson(route('admin.events'))->assertUnauthorized();
    $this->actingAs(User::factory()->create())->getJson(route('admin.events'))->assertForbidden();
    $admin = fundedSponsor();
    $this->actingAs($admin)->get(route('admin.events'))->assertOk()->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8');
    $admin->forceFill(['blocked_at' => now()])->save();
    $this->getJson(route('admin.events'))->assertForbidden();
});

test('an admin refresh includes totals, user balances and the current audit without a cached interval', function () {
    $admin = fundedSponsor();
    $player = User::factory()->create();
    $this->actingAs($admin);
    $this->get(route('admin.index'))->assertInertia(fn (Assert $p) => $p->where('audit.entries', 1)->where('stats.total', 1));
    app(Vietcoin::class)->transfer($admin, (string) Str::uuid(), VietcoinAccount::numberFor($player->id), 300, 'Test');
    $this->get(route('admin.index', ['q' => '#'.$player->id]))->assertInertia(fn (Assert $p) => $p
        ->where('stats.totals.outgoing', 300)->where('audit.entries', 3)->where('audit.total', 0)
        ->where('vietcoinBalance', Vietcoin::ADMIN_OPENING_BALANCE - 300)->where('players.0.balance', 10300));
});

test('a prior Liêng deposit is separated from current funds and settled once after the player switches tables', function () {
    $this->freezeTime();
    $admin = fundedSponsor();
    $player = User::factory()->create();
    $seats = [['id' => $player->id, 'name' => $player->name, 'bot' => false], ...GameBots::liengSeats(5)];
    $state = Hand::deal($seats, 'computer', 100, 0)->store();
    $state['cap'] = 300; // Original three-ante escrow, before individual bot funds.
    $hand = new Hand($state);
    $id = $hand->store()['id'];
    foreach ([$player, $admin] as $user) {
        $amount = $user->is_admin ? 1500 : 100;
        LiengWager::create(['match_id' => $id, 'user_id' => $user->id, 'game' => 'lieng', 'reserved' => $amount,
            'expires_at' => now()->addDay(), 'solo_hand' => $user->is_admin ? null : $hand->store(),
            'bot_count' => $user->is_admin ? 5 : 0, 'bot_ids' => $user->is_admin ? array_keys(GameBots::ROSTERS['lieng']) : null]);
        VietcoinAccountant::post($user, "hold:{$id}:{$user->id}", 'hold', 'lieng', -$amount);
    }
    $this->actingAs($admin)->get(route('admin.index'))->assertInertia(fn (Assert $p) => $p
        ->where('stats.reserved', 0)->where('stats.legacyReserved', 1500)
        ->where('stats.legacyHolds.0.id', $id)->where('stats.legacyHolds.0.game', 'lieng')
        ->where('stats.bots', fn ($bots) => $bots->sum('reserved') === 0));
    $wallet = app(Vietcoin::class);
    config(['session.driver' => 'database']);
    $this->travel(10)->minutes();
    DB::table('sessions')->insert(['id' => 'test-current', 'user_id' => $player->id, 'last_activity' => now()->timestamp, 'payload' => base64_encode(serialize(['lieng' => ['hand' => ['id' => $id]]]))]);
    $wallet->retireInactiveSolo();
    $this->travel(100)->seconds();
    $wallet->reconcileLieng();
    $this->assertDatabaseHas('lieng_wagers', ['match_id' => $id, 'status' => 'held', 'user_id' => $player->id]);
    DB::table('sessions')->where('id', 'test-current')->update([
        'payload' => base64_encode(serialize(['lieng' => ['hand' => ['id' => (string) Str::uuid()]]])),
    ]);
    $wallet->retireInactiveSolo();
    $this->travel(Vietcoin::SOLO_PRESENCE_SECONDS + 1)->seconds();
    $wallet->reconcileLieng();
    $count = VietcoinEntry::count();
    $wallet->reconcileLieng();
    expect(VietcoinEntry::count())->toBe($count)
        ->and($player->refresh()->vietcoin_balance)->toBe(9900)
        ->and($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE + 100)
        ->and(app(VietcoinAccountant::class)->report()['findings'])->toBe([]);
    $this->assertDatabaseMissing('lieng_wagers', ['status' => 'held']);
    $this->assertDatabaseCount('bot_funds', 0);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

test('only a live solo owner can renew a paid game and disappearing clients settle once', function (string $game) {
    $this->freezeTime();
    $admin = fundedSponsor();
    $player = User::factory()->create();
    $another = User::factory()->create();
    $data = $this->actingAs($player)->postJson(route("games.$game.start"), ['mode' => 'computer', 'color' => 'w', 'stake' => 100])->assertOk()->json('game');
    // A Phỏm deal may immediately win with no turn.
    if ($game === 'phom' && $data['winner'] !== null) {
        $this->postJson(route('vietcoin.exit-solo'), ['id' => $data['id']])->assertNoContent();
        $this->assertDatabaseMissing('bot_funds', ['closed_at' => null]);

        return;
    }
    $id = $data['id'];
    $wallet = app(Vietcoin::class);
    $this->travel(70)->seconds();
    $this->actingAs($another)->postJson(route('vietcoin.heartbeat'), ['id' => $id])->assertConflict();
    $this->actingAs($player)->postJson(route('vietcoin.heartbeat'), ['id' => $id])->assertNoContent();
    $this->travel(25)->seconds();
    $wallet->reconcile();
    $wallet->reconcileLieng();
    $this->assertDatabaseHas('bot_funds', ['match_id' => $id, 'closed_at' => null]);
    $this->travel(70)->seconds();
    $this->postJson(route('vietcoin.heartbeat'), ['id' => $id])->assertConflict();
    $wallet->reconcile();
    $wallet->reconcileLieng();
    $count = VietcoinEntry::count();
    $wallet->exitSolo($player->id, $id);
    expect(VietcoinEntry::count())->toBe($count)
        ->and($player->refresh()->vietcoin_balance + $admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE + 10000)
        ->and(app(VietcoinAccountant::class)->report()['findings'])->toBe([]);
    $this->assertDatabaseMissing('bot_funds', ['closed_at' => null]);
    $this->assertDatabaseMissing('lieng_wagers', ['status' => 'held']);
    $this->assertDatabaseMissing('vietcoin_wagers', ['status' => 'held']);
})->with(['chess', 'xiangqi', 'pool', 'lieng', 'phom', 'poker']);

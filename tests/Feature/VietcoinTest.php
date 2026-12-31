<?php

use App\Arcade\Vietcoin;
use App\Chess\ChessMatch;
use App\Models\ChessRoom;
use App\Models\User;
use App\Models\VietcoinEntry;
use App\Models\VietcoinWager;
use App\Pool\PoolMatch;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    User::factory()->create(['is_admin' => true, 'vietcoin_balance' => Vietcoin::ADMIN_OPENING_BALANCE]);
});

test('only accounts can stake Vietcoin and practice can still start for guests', function (string $game) {
    $this->postJson(route("games.{$game}.start"), ['mode' => 'computer', 'color' => 'w', 'stake' => 500])
        ->assertUnprocessable()->assertJsonValidationErrors('stake');
    $this->postJson(route("games.{$game}.start"), ['mode' => 'computer', 'color' => 'w', 'stake' => 0])
        ->assertOk()->assertJsonPath('walletBalance', null)->assertJsonPath('wager', null);
    $this->get(route('vietcoin.index'))->assertRedirect(route('login'));
    $this->assertDatabaseCount('vietcoin_wagers', 0);
})->with(['chess', 'pool', 'xiangqi']);

test('both games debit one wallet and a repeated winning shot pays only once', function () {
    $player = User::factory()->create();
    $this->actingAs($player);
    $settings = ['mode' => 'computer', 'color' => 'w', 'stake' => 5000];

    $chess = $this->postJson(route('games.chess.start'), $settings)
        ->assertOk()->assertJsonPath('walletBalance', 5000)->json('game.id');
    $game = $this->postJson(route('games.pool.start'), $settings)
        ->assertOk()->assertJsonPath('walletBalance', 0)->json('game');
    $pool = $game['id'];
    $this->postJson(route('games.chess.start'), ['mode' => 'computer', 'color' => 'w', 'stake' => 500])
        ->assertUnprocessable()->assertJsonValidationErrors('stake');
    $this->assertDatabaseHas('vietcoin_wagers', ['id' => $chess, 'status' => 'held']);

    $winning = (new PoolMatch($pool, 'computer', 'w'))->store();
    $winning['breaking'] = false;
    $winning['groups'] = ['w' => 'solid', 'b' => 'stripe'];
    $winning['balls'] = [[0, 500.0, 240.0], [8, 500.0, 85.0], [10, 710.0, 320.0]];
    $this->withSession(['pool.match' => $winning]);
    $shot = ['id' => $pool, 'version' => 0, 'angle' => -90, 'power' => 52];

    $this->postJson(route('games.pool.shot'), $shot)->assertOk()
        ->assertJsonPath('game.winner', 'w')->assertJsonPath('wager.payout', 10000)->assertJsonPath('walletBalance', 10000);
    $this->postJson(route('games.pool.shot'), $shot)->assertConflict()->assertJsonPath('walletBalance', 10000);
    expect($player->refresh()->vietcoin_balance)->toBe(10000);
    expect(VietcoinEntry::query()->where('user_id', $player->id)->count())->toBe(4);
    $this->assertDatabaseCount('vietcoin_entries', 6);
    $this->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page
        ->component('vietcoin')->where('vietcoinBalance', 10000)->has('entries', 4)
        ->where('entries.0.kind', 'win')->where('entries.0.from.name', $game['bot']['name'].' · Máy')->where('entries.0.delta', 5000)
        ->where('entries.0.from.botId', $game['bot']['id'])->where('entries.0.opponent.botId', $game['bot']['id'])
        ->where('entries.1.kind', 'stake_return')->where('entries.1.delta', 5000));
});

test('a drawn chess match returns exactly the held stake', function () {
    $this->actingAs(User::factory()->create());
    $id = $this->postJson(route('games.chess.start'), ['mode' => 'computer', 'color' => 'w', 'stake' => 500])
        ->assertOk()->assertJsonPath('walletBalance', 9500)->json('game.id');
    $match = new ChessMatch($id, 'computer', 'w', '4k3/8/8/8/8/8/8/R3K3 w - - 99 1');
    $this->withSession(['chess.match' => $match->store()]);
    $this->postJson(route('games.chess.move'), ['id' => $id, 'version' => 0, 'from' => 'e1', 'to' => 'f1'])
        ->assertOk()->assertJsonPath('game.status', 'fifty_move')
        ->assertJsonPath('wager.status', 'refunded')->assertJsonPath('wager.payout', 500)->assertJsonPath('walletBalance', 10000);
});

test('room stakes need consent and both balances, then the winner and replay are settled atomically', function (string $game) {
    [$host, $guest] = User::factory()->count(2)->create();
    $base = "games.{$game}.rooms.";
    $room = $this->actingAs($host)->postJson(route($base.'create'), [
        'name' => 'Phòng Vietcoin', 'public' => false, 'stake' => 1000,
    ])->assertCreated()->assertJsonPath('stake', 1000)->json();
    $code = $room['code'];
    $this->get($room['href'])->assertOk();
    $id = $this->getJson(route($base.'sync', $code))->json('game.id');
    $revision = ['id' => $id, 'version' => 0];
    $this->actingAs($guest)->postJson(route($base.'join'), ['code' => $code])
        ->assertConflict()->assertJsonPath('confirmStake.stake', 1000);
    $this->postJson(route($base.'join'), ['code' => $code, 'stake' => 1000])->assertOk();
    $this->get($room['href'])->assertOk();
    $this->postJson(route($base.'ready', $code), $revision + ['ready' => true])
        ->assertOk()->assertJsonPath('walletBalance', 10000)->assertJsonPath('room.status', 'ready');
    $host->vietcoin_balance = 500;
    $host->save();
    $this->actingAs($host)->postJson(route($base.'ready', $code), $revision + ['ready' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('stake');
    expect($guest->refresh()->vietcoin_balance)->toBe(10000);
    $this->assertDatabaseCount('vietcoin_wagers', 0);
    $host->vietcoin_balance = 10000;
    $host->save();

    $this->postJson(route($base.'ready', $code), $revision + ['ready' => true])
        ->assertOk()->assertJsonPath('room.status', 'playing')->assertJsonPath('walletBalance', 9000);
    $this->postJson(route($base.'resign', $code), $revision)
        ->assertOk()->assertJsonPath('walletBalance', 9000)->assertJsonPath('wager.payout', 0);
    $this->actingAs($guest)->getJson(route($base.'sync', $code))
        ->assertOk()->assertJsonPath('wager.payout', 2000)->assertJsonPath('walletBalance', 11000);

    $this->actingAs($host)->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page
        ->where('entries.0.kind', 'hold')->where('entries.0.matchId', $id)
        ->where('entries.0.opponent.userId', $guest->id)->where('entries.0.winner.userId', $guest->id)
        ->where('entries.0.wagerStatus', 'paid'));

    $this->actingAs($guest);
    $offer = $this->postJson(route($base.'rematch', $code), ['id' => $id, 'version' => 1, 'action' => 'offer'])
        ->assertOk()->json('room.rematch.id');
    $next = $this->actingAs($host)->postJson(route($base.'rematch', $code), [
        'id' => $id, 'version' => 1, 'action' => 'accept', 'offer' => $offer,
    ])->assertOk()->assertJsonPath('walletBalance', 8000)->assertJsonPath('wager.status', 'held')->json('game.id');
    expect($next)->not->toBe($id);

    ChessRoom::query()->where('code', $code)->delete();
    app(Vietcoin::class)->reconcile();
    app(Vietcoin::class)->reconcile();
    expect($host->refresh()->vietcoin_balance)->toBe(9000)->and($guest->refresh()->vietcoin_balance)->toBe(11000);
    $this->assertDatabaseHas('vietcoin_wagers', ['id' => $next, 'status' => 'refunded']);
})->with(['chess', 'pool', 'xiangqi']);

test('a guest win survives login and can be claimed only once across accounts', function () {
    $match = new PoolMatch((string) Str::uuid(), 'computer', 'w');
    $state = $match->store();
    $state['breaking'] = false;
    $state['groups'] = ['w' => 'solid', 'b' => 'stripe'];
    $state['balls'] = [[0, 500.0, 240.0], [8, 500.0, 85.0], [10, 710.0, 320.0]];
    $this->withSession(['pool.match' => $state]);
    $this->postJson(route('games.pool.shot'), ['id' => $match->id, 'version' => 0, 'angle' => -90, 'power' => 52])
        ->assertOk()->assertJsonPath('guestReward', 500)->assertJsonPath('walletBalance', null);
    $guestReward = ['id' => $match->id, 'game' => 'pool', 'amount' => 500];
    $this->assertDatabaseCount('vietcoin_entries', 0);
    $this->get(route('vietcoin.index'))->assertRedirect(route('login'));

    [$player, $other] = User::factory()->count(2)->create();
    $this->post(route('login.store'), ['email' => $player->email, 'password' => 'password'])
        ->assertRedirect(route('vietcoin.index'));
    $this->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page->where('guestReward', 500));
    $this->post(route('vietcoin.claim'))->assertRedirect(route('vietcoin.index'));
    $this->post(route('vietcoin.claim'))->assertRedirect(route('vietcoin.index'));
    $this->actingAs($other)->withSession(['vietcoin.guestReward' => $guestReward])
        ->post(route('vietcoin.claim'))->assertRedirect(route('vietcoin.index'));
    expect($player->refresh()->vietcoin_balance)->toBe(10500)->and($other->refresh()->vietcoin_balance)->toBe(10000);
    expect(VietcoinEntry::query()->where('kind', 'guest_win')->count())->toBe(1);
    expect(VietcoinWager::query()->count())->toBe(0);
});

test('a missing player forfeits a paid room after their reconnect lease expires', function () {
    [$host, $guest] = User::factory()->count(2)->create();
    $base = 'games.chess.rooms.';
    $room = $this->actingAs($host)->postJson(route($base.'create'), [
        'name' => 'Phòng mất kết nối', 'public' => false, 'stake' => 500,
    ])->assertCreated()->json();
    $code = $room['code'];
    $hostView = $this->get($room['href'])->viewData('page');
    $hostLease = data_get($hostView, 'props.presence');
    $revision = ['id' => data_get($hostView, 'props.game.id'), 'version' => 0];
    $this->actingAs($guest)->postJson(route($base.'join'), ['code' => $code, 'stake' => 500])->assertOk();
    $guestLease = data_get($this->get($room['href'])->viewData('page'), 'props.presence');
    $this->postJson(route($base.'ready', $code), $revision + ['ready' => true])->assertOk();
    $this->actingAs($host)->postJson(route($base.'ready', $code), $revision + ['ready' => true])->assertOk();
    $this->actingAs($guest)->postJson(route($base.'leave', $code), ['presence' => $guestLease, 'defer' => true])
        ->assertNoContent();
    $sync = route($base.'sync', ['code' => $code, 'presence' => $hostLease]);
    $this->actingAs($host)->getJson($sync)->assertOk()->assertJsonPath('room.status', 'playing');
    $this->travel(7)->seconds();
    $this->getJson($sync)->assertOk()->assertJsonPath('game.winner', 'w')->assertJsonPath('walletBalance', 10500);
    $this->getJson($sync)->assertOk()->assertJsonPath('walletBalance', 10500);
    expect($guest->refresh()->vietcoin_balance)->toBe(9500);
});

test('a preview requires setup and any affordable whole-coin stake can start a match', function (string $game, string $path, string $action, array $move) {
    $player = User::factory()->create();
    $this->actingAs($player)->get($path)->assertInertia(fn (Assert $page) => $page
        ->where('needsStakeChoice', true));
    $preview = session($game.'.match')['id'];
    $this->postJson(route("games.{$game}.{$action}"), ['id' => $preview, 'version' => 0] + $move)
        ->assertUnprocessable()->assertJsonValidationErrors('stake');

    $settings = ['mode' => 'computer', 'color' => 'w'];
    foreach ([-1, 737.5, '737', 10001, 4294967296] as $invalid) {
        $this->postJson(route("games.{$game}.start"), $settings + ['stake' => $invalid])
            ->assertUnprocessable()->assertJsonValidationErrors('stake');
    }

    $id = $this->postJson(route("games.{$game}.start"), $settings + ['stake' => 737])
        ->assertOk()->assertJsonPath('wager.stake', 737)->assertJsonPath('walletBalance', 9263)->json('game.id');
    $this->get($path)->assertInertia(fn (Assert $page) => $page
        ->where('needsStakeChoice', true)->where('game.version', 0)->where('wager', null));
    expect(session($game.'.match')['id'])->not->toBe($id);
    $this->assertDatabaseHas('vietcoin_wagers', ['id' => $id, 'status' => 'lost']);
    $this->postJson(route("games.{$game}.resign"), ['id' => $id, 'version' => 0])
        ->assertConflict()->assertJsonPath('walletBalance', 9263);
})->with([
    ['chess', '/game-online/co-vua', 'move', ['from' => 'e2', 'to' => 'e4']],
    ['pool', '/game-online/bi-a', 'shot', ['angle' => 0, 'power' => 100]],
    ['xiangqi', '/game-online/co-tuong', 'move', ['from' => 'e3', 'to' => 'e4']],
]);

test('online rematches use the new custom stake only after the opponent accepts', function () {
    [$host, $guest] = User::factory()->count(2)->create();
    $route = 'games.xiangqi.rooms.';
    $room = $this->actingAs($host)->postJson(route($route.'create'), [
        'name' => 'Mức cược mới', 'public' => true, 'stake' => 23,
    ])->assertCreated()->json();
    $code = $room['code'];
    $this->get($room['href'])->assertOk();
    $revision = ['id' => $this->getJson(route($route.'sync', $code))->json('game.id'), 'version' => 0];
    $this->actingAs($guest)->postJson(route($route.'join'), ['code' => $code, 'preview' => true])
        ->assertConflict()->assertJsonPath('confirmStake.stake', 23);
    $this->postJson(route($route.'join'), ['code' => $code, 'stake' => 23])->assertOk();
    $this->get($room['href'])->assertOk();
    $this->postJson(route($route.'ready', $code), $revision + ['ready' => true])->assertOk();
    $this->actingAs($host)->postJson(route($route.'ready', $code), $revision + ['ready' => true])
        ->assertOk()->assertJsonPath('walletBalance', 9977);
    $this->postJson(route($route.'resign', $code), $revision)->assertOk();
    $revision['version'] = 1;

    $offer = $this->postJson(route($route.'rematch', $code), $revision + ['action' => 'offer', 'stake' => 737])
        ->assertOk()->assertJsonPath('room.rematch.stake', 737)->assertJsonPath('room.stake', 23)
        ->assertJsonPath('walletBalance', 9977)->json('room.rematch.id');
    $this->actingAs($guest)->postJson(route($route.'rematch', $code), $revision + ['action' => 'accept', 'offer' => $offer])
        ->assertOk()->assertJsonPath('room.stake', 737)->assertJsonPath('wager.stake', 737)->assertJsonPath('walletBalance', 9286);
    expect($host->refresh()->vietcoin_balance)->toBe(9240);
});

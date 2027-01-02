<?php

use App\Arcade\GameBots;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Chess\ChessMatch;
use App\Lieng\Hand;
use App\Models\LiengRoom;
use App\Models\LiengWager;
use App\Models\User;
use App\Models\VietcoinAccount;
use App\Models\VietcoinEntry;
use App\Models\VietcoinWager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

test('each duel escrows both stakes and retains the bot win until exit and then collects exactly once', function (string $game) {
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 300000]);
    $player = User::factory()->create();
    $state = $this->actingAs($player)->postJson(route("games.$game.start"), [
        'mode' => 'computer', 'stake' => 500, 'color' => 'w', 'botId' => 'fake',
    ])->assertOk()->assertJsonPath('walletBalance', 9500)->json('game');
    $id = $state['id'];
    $bot = $state['bot'];
    expect(GameBots::ROSTERS[$game][$bot['id']])->toBe($bot['name']);
    expect($admin->refresh()->vietcoin_balance)->toBe(297500);
    $this->assertDatabaseHas('vietcoin_wagers', ['id' => $id, 'bot_id' => $bot['id'], 'first_user_id' => $player->id, 'second_user_id' => null, 'bot_funded' => true, 'status' => 'held']);
    $this->postJson(route("games.$game.resign"), ['id' => $id, 'version' => 0])->assertOk()->assertJsonPath('wager.payout', 0)
        ->assertJsonPath('game.bot', $bot);
    $this->postJson(route("games.$game.resign"), ['id' => $id, 'version' => 0])->assertConflict();
    $this->assertDatabaseHas('bot_performances', ['bot_id' => $bot['id'], 'wins' => 1, 'losses' => 0, 'draws' => 0]);
    expect($admin->refresh()->vietcoin_balance)->toBe(297500);
    $this->assertDatabaseHas('bot_funds', ['match_id' => $id, 'balance' => 3000, 'held' => 0, 'closed_at' => null]);
    foreach ([1, 2] as $retry) {
        $this->postJson(route('vietcoin.exit-solo'), ['id' => $id])->assertNoContent();
    }
    expect($admin->refresh()->vietcoin_balance)->toBe(300500)
        ->and($player->refresh()->vietcoin_balance)->toBe(9500)
        ->and(VietcoinWager::findOrFail($id)->winner_id)->toBeNull()
        ->and((int) VietcoinEntry::sum('delta'))->toBe(0);
    $this->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page
        ->where('entries.0.winner.botId', $bot['id'])->where('entries.0.opponent.userId', null));
    $this->actingAs($admin)->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page
        ->where('entries.0.note', fn (string $note) => str_contains($note, $bot['id']))
        ->where('entries.0.from.botId', $bot['id'])->where('entries.0.delta', 500)
        ->where('entries.1.kind', 'bot_return'));
})->with(['chess', 'pool', 'xiangqi']);

test('all four games reserve against one admin balance and show each active bot exactly once', function () {
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 200000]);
    $player = User::factory()->create();
    $this->actingAs($player);
    $expected = [];
    foreach (['chess' => 100, 'pool' => 200, 'xiangqi' => 300] as $game => $stake) {
        $bot = $this->postJson(route("games.$game.start"), ['mode' => 'computer', 'color' => 'w', 'stake' => $stake])
            ->assertOk()->json('game.bot');
        $expected[$bot['id']] = $stake;
    }
    $seats = $this->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => 100, 'balanced' => true])->assertOk()->json('game.seats');
    expect($seats[0]['botId'])->toBeNull();
    foreach (array_slice($seats, 1) as $seat) {
        expect(GameBots::ROSTERS['lieng'][$seat['botId']])->toBe($seat['name']);
        $expected[$seat['botId']] = 300;
    }
    expect($expected)->toHaveCount(8)
        ->and($admin->refresh()->vietcoin_balance)->toBe(194500)
        ->and($player->refresh()->vietcoin_balance)->toBe(9300);
    $this->assertDatabaseCount('users', 2);
    $this->assertDatabaseCount('vietcoin_accounts', 2);
    $this->actingAs($admin)->get(route('admin.index'))->assertInertia(fn (Assert $page) => $page
        ->where('stats.reserved', 2100)->where('stats.legacyReserved', 0)->has('stats.bots', 25)
        ->where('stats.bots', function ($bots) use ($expected) {
            expect($bots->pluck('id')->unique())->toHaveCount(25);
            foreach ($bots as $bot) {
                expect($bot['reserved'])->toBe($expected[$bot['id']] ?? 0);
            }

            return true;
        }));
});

test('local human matches do not allocate a bot or touch the admin account', function (string $game) {
    $admin = User::factory()->create(['is_admin' => true]);
    $player = User::factory()->create();
    $this->actingAs($player)->postJson(route("games.$game.start"), ['mode' => 'local', 'color' => 'w', 'stake' => 0])
        ->assertOk()->assertJsonPath('game.bot', null);
    $this->assertDatabaseCount('vietcoin_entries', 0);
    expect($admin->refresh()->vietcoin_balance)->toBe(10000);
})->with(['chess', 'pool', 'xiangqi']);

test('a win against a bot debits the admin and the entire draw stake is released to both wallets', function () {
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 100000]);
    $user = User::factory()->create();
    $this->actingAs($user);
    foreach (['4k3/8/8/8/8/8/8/R3K3 w - - 99 1', '7k/5Q2/6K1/8/8/8/8/8 w - - 0 1'] as $n => $fen) {
        $id = $this->postJson(route('games.chess.start'), ['mode' => 'computer', 'stake' => 200, 'color' => 'w'])->assertOk()->json('game.id');
        $match = new ChessMatch($id, 'computer', 'w', $fen);
        $this->withSession(['chess.match' => $match->store()]);
        $this->postJson(route('games.chess.move'), ['id' => $id, 'version' => 0, 'from' => $n === 0 ? 'e1' : 'f7', 'to' => $n === 0 ? 'f1' : 'g7'])
            ->assertOk()->assertJsonPath('wager.payout', $n === 0 ? 200 : 400);
        $this->postJson(route('vietcoin.exit-solo'), ['id' => $id])->assertNoContent();
        expect($user->refresh()->vietcoin_balance)->toBe(10000 + $n * 200)
            ->and($admin->refresh()->vietcoin_balance)->toBe(100000 - $n * 200);
    }
    expect(VietcoinEntry::where('kind', 'win')->sole()->counterparty['userId'])->toBeNull();
});

test('expired duels pay the bot once and unbacked legacy games are refunded', function () {
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 300000]);
    $player = User::factory()->create();
    $this->actingAs($player)->postJson(route('games.chess.start'), ['mode' => 'computer', 'stake' => 600, 'color' => 'w'])->assertOk();
    $legacy = VietcoinWager::create(['id' => (string) Str::uuid(), 'game' => 'pool', 'status' => 'held', 'first_user_id' => $player->id, 'amount' => 125, 'expires_at' => now()->addHour()]);
    VietcoinAccountant::post($player->refresh(), 'hold:'.$legacy->id.':'.$player->id, 'hold', 'pool', -125);
    $this->travel(25)->hours();
    app(Vietcoin::class)->reconcile();
    app(Vietcoin::class)->reconcile();
    expect($admin->refresh()->vietcoin_balance)->toBe(300600)
        ->and($player->refresh()->vietcoin_balance)->toBe(9400)
        ->and($legacy->refresh()->status)->toBe('refunded');
});

test('missing, shared or insufficient funds cannot start a paid bot game', function (string $game) {
    $player = User::factory()->create();
    $details = ['mode' => 'computer', 'stake' => 100, 'color' => 'w'];
    $route = route("games.$game.start");
    $this->actingAs($player)->postJson($route, $details)->assertUnprocessable()->assertJsonValidationErrors('stake');
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => $game === 'lieng' ? 1499 : 99]);
    $this->postJson($route, $details)->assertUnprocessable()->assertJsonValidationErrors('stake');
    $admin->vietcoin_balance = 10000;
    $admin->save();
    $this->actingAs($admin)->postJson($route, $details)->assertUnprocessable()->assertJsonValidationErrors('stake');
    expect($player->refresh()->vietcoin_balance)->toBe(10000)
        ->and($admin->refresh()->vietcoin_balance)->toBe(10000);
    $this->assertDatabaseCount('vietcoin_entries', 0);
    $this->assertDatabaseCount('vietcoin_wagers', 0);
    $this->assertDatabaseCount('lieng_wagers', 0);
})->with(['chess', 'pool', 'xiangqi', 'lieng']);

test('five bot reserves cannot fund another game or transfer and are released after a solo fold', function () {
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 50000]);
    $user = User::factory()->create();
    $id = $this->actingAs($user)->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => 100])
        ->assertOk()->assertJsonPath('walletBalance', 9900)->json('game.id');
    expect($admin->refresh()->vietcoin_balance)->toBe(47500);
    $this->assertDatabaseMissing('lieng_wagers', ['user_id' => $admin->id]);
    expect(DB::table('bot_funds')->where('match_id', $id)->where('held', 500)->count())->toBe(5);
    $this->postJson(route('games.chess.start'), ['mode' => 'computer', 'stake' => 301, 'color' => 'w'])->assertUnprocessable();
    $this->actingAs($admin)->get(route('admin.index'))->assertInertia(fn (Assert $page) => $page->where('stats.reserved', 2500));
    $this->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page
        ->where('entries.0.note', fn (string $note) => str_contains($note, 'lieng-')));
    $this->postJson(route('vietcoin.transfer.send'), [
        'account' => VietcoinAccount::numberFor($user->id), 'amount' => 47501, 'requestId' => (string) Str::uuid(),
    ])->assertUnprocessable();
    $this->actingAs($user)->get(route('games.lieng.play'))->assertOk();
    $this->get(route('games.lieng.play'))->assertOk();
    $this->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page
        ->where('entries.0.winner.userId', null)
        ->where('entries.0.winner.botId', fn (string $id) => isset(GameBots::ROSTERS['lieng'][$id])));
    expect($admin->refresh()->vietcoin_balance)->toBe(50100)
        ->and($user->refresh()->vietcoin_balance)->toBe(9900)
        ->and(LiengWager::where('match_id', $id)->where('status', 'held')->count())->toBe(0)
        ->and((int) VietcoinEntry::sum('delta'))->toBe(0);
});

test('a mixed online hand attributes each bot and refunds unused or unmatched chips without minting', function () {
    [$first, $second] = User::factory()->count(2)->create();
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 100000]);
    $players = [
        ['id' => $first->id, 'name' => 'A', 'bot' => false], ['id' => $second->id, 'name' => 'B', 'bot' => false],
        ...GameBots::liengSeats(2),
    ];
    $room = LiengRoom::create(['code' => 'ABCD1234', 'is_public' => true, 'name' => 'Bàn thử', 'stake' => 100, 'members' => []]);
    $wallet = app(Vietcoin::class);
    $hand = Hand::deal($players, 'online', 100, 0, walletBetting: true);
    DB::transaction(fn () => $wallet->holdLieng($hand, [$first->id, $second->id], $room->id));
    expect($admin->refresh()->vietcoin_balance)->toBe(99000);
    $state = $hand->store();
    $state['seats'][0]['cards'] = [48, 49, 50];
    $state['seats'][1]['cards'] = [20, 22, 24];
    $state['seats'][2]['cards'] = [10, 13, 14];
    $state['seats'][3]['cards'] = [0, 2, 5];
    $hand = new Hand($state);
    DB::transaction(function () use ($wallet, $hand) {
        $wallet->playLieng($hand, 0, 'raise', 350);
        $wallet->playLieng($hand, 1, 'fold', null);
        $hand->play(2, 'call');
        $hand->play(3, 'fold');
        $wallet->finishLieng($hand);
        $wallet->finishLieng($hand);
    });
    expect($admin->refresh()->vietcoin_balance)->toBe(99000);
    VietcoinAccountant::collectBots($hand->store()['id']);
    expect($first->refresh()->vietcoin_balance)->toBe(10650)
        ->and($second->refresh()->vietcoin_balance)->toBe(9900)
        ->and($admin->refresh()->vietcoin_balance)->toBe(99450)
        ->and((int) VietcoinEntry::sum('delta'))->toBe(0);
    expect((int) DB::table('bot_entries')->where('kind', 'payment')->sum('held_delta'))->toBe(-550);
    foreach (['lieng-1', 'lieng-2'] as $botId) {
        $this->assertDatabaseHas('bot_performances', ['bot_id' => $botId, 'wins' => 0, 'losses' => 1]);
    }
    $botWins = VietcoinEntry::where('user_id', $first->id)->where('kind', 'win')->get()
        ->filter(fn (VietcoinEntry $row) => isset($row->counterparty['botId']));
    expect($botWins->pluck('delta')->sort()->values()->all())->toBe([100, 450]);
    expect($botWins->pluck('counterparty.botId')->sort()->values()->all())->toBe(['lieng-1', 'lieng-2']);
});

test('neither the funding admin nor a player with an unsettled stake can delete the wallet', function (string $game) {
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 100000]);
    $user = User::factory()->create();
    $this->actingAs($admin)->deleteJson(route('profile.destroy'), ['password' => 'password'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->actingAs($user)->postJson(route("games.$game.start"), ['mode' => 'computer', 'stake' => 100, 'color' => 'w'])->assertOk();
    $this->deleteJson(route('profile.destroy'), ['password' => 'password'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->assertDatabaseCount('users', 2);
})->with(['chess', 'lieng']);

test('a duplicate payout key rolls back the entire settlement including the stake return', function () {
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 300000]);
    $user = User::factory()->create();
    $id = $this->actingAs($user)->postJson(route('games.chess.start'), ['mode' => 'computer', 'color' => 'w', 'stake' => 500])
        ->assertOk()->json('game.id');
    $botId = VietcoinWager::findOrFail($id)->bot_id;
    VietcoinEntry::create([
        'user_id' => $admin->id, 'event_key' => "bot_profit:{$id}:{$botId}", 'kind' => 'win',
        'game' => 'chess', 'delta' => 500, 'balance_after' => 297500,
    ]);
    $this->travel(25)->hours();
    expect(fn () => app(Vietcoin::class)->reconcile())->toThrow(LogicException::class, 'Duplicate Vietcoin ledger entry.')
        ->and($admin->refresh()->vietcoin_balance)->toBe(297500)
        ->and($user->refresh()->vietcoin_balance)->toBe(9500)
        ->and(VietcoinWager::findOrFail($id)->status)->toBe('held');
    $this->assertDatabaseMissing('vietcoin_entries', ['kind' => 'bot_return']);
});

test('claimed guest bonuses are drawn from the admin once', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $user = User::factory()->create();
    $reward = ['vietcoin.guestReward' => ['id' => (string) Str::uuid(), 'game' => 'lieng', 'amount' => 500]];
    $this->actingAs($user)->withSession($reward)->post(route('vietcoin.claim'))->assertRedirect();
    $this->withSession($reward)->post(route('vietcoin.claim'))->assertRedirect();
    expect($user->refresh()->vietcoin_balance)->toBe(10500)
        ->and($admin->refresh()->vietcoin_balance)->toBe(9500)
        ->and((int) VietcoinEntry::sum('delta'))->toBe(0);
});

test('a missing or depleted fund leaves the guest bonus available for a later claim', function () {
    $user = User::factory()->create();
    $reward = ['id' => (string) Str::uuid(), 'game' => 'chess', 'amount' => 500];
    $this->actingAs($user)->withSession(['vietcoin.guestReward' => $reward])
        ->post(route('vietcoin.claim'))->assertSessionHasErrors('reward')->assertSessionHas('vietcoin.guestReward', $reward);
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 499]);
    $this->post(route('vietcoin.claim'))->assertSessionHasErrors('reward')->assertSessionHas('vietcoin.guestReward', $reward);
    $this->assertDatabaseCount('vietcoin_entries', 0);
    $admin->increment('vietcoin_balance', 1);
    $this->post(route('vietcoin.claim'))->assertSessionMissing('vietcoin.guestReward');
    expect($user->refresh()->vietcoin_balance)->toBe(10500)
        ->and($admin->refresh()->vietcoin_balance)->toBe(0);
});

test('online auto-deal waits for the bot wallet before taking the next ante', function () {
    $this->freezeTime();
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 49999]);
    $player = User::factory()->create();
    $seats = [
        ['id' => $player->id, 'name' => $player->name, 'bot' => false],
        ['id' => null, 'name' => 'Máy 1', 'bot' => true],
    ];
    $previous = Hand::deal($seats, 'online', 100, 0, walletBetting: true);
    $previous->play(0, 'fold');
    $this->travel(Hand::BETWEEN_SECONDS)->seconds();
    $room = LiengRoom::create([
        'code' => 'WAIT1234', 'balanced' => true, 'is_public' => true, 'name' => 'Bàn thử', 'stake' => 100,
        'members' => [['id' => $player->id, 'name' => $player->name, 'ready' => true, 'seen' => now()->getTimestamp()]],
        'hand' => $previous->store(),
    ]);
    $room->table_settings = array_replace($room->settings(), ['bots' => 1, 'running' => true]);
    $room->save();
    $sync = route('games.lieng.rooms.sync', $room->code);
    $this->actingAs($player)->postJson($sync)->assertOk()->assertJsonPath('room.paused', true)
        ->assertJsonPath('game.id', $previous->store()['id'])->assertJsonPath('walletBalance', 10000);
    $this->postJson($sync)->assertOk()->assertJsonPath('room.paused', true);
    $this->assertDatabaseCount('lieng_wagers', 0);
    $this->assertDatabaseCount('vietcoin_entries', 0);
    $admin->increment('vietcoin_balance', 1);
    $this->travel(Hand::BETWEEN_SECONDS)->seconds();
    $this->postJson($sync)->assertOk();
    $this->postJson($sync)->assertOk()->assertJsonPath('room.paused', false)->assertJsonPath('walletBalance', 9900);
    $this->assertDatabaseCount('lieng_wagers', 1);
    $this->assertDatabaseCount('bot_funds', 1);
    expect($admin->refresh()->vietcoin_balance)->toBe(49500);
});

test('a chess bot stays for five losses, then a new opponent gets a separate fund', function () {
    $admin = fundedSponsor();
    $player = User::factory()->create();
    $this->actingAs($player);
    $settings = ['mode' => 'computer', 'stake' => 100, 'color' => 'w'];
    $first = null;
    foreach (range(1, 5) as $round) {
        $game = $this->postJson(route('games.chess.start'), $settings)->assertOk()->json('game');
        $first ??= $game['bot']['id'];
        expect($game['bot']['id'])->toBe($first);
        $mate = new ChessMatch($game['id'], 'computer', 'w', '7k/5Q2/6K1/8/8/8/8/8 w - - 0 1', botId: $first);
        $this->withSession(['chess.match' => $mate->store()]);
        $this->postJson(route('games.chess.move'), [
            'id' => $game['id'], 'version' => 0, 'from' => 'f7', 'to' => 'g7',
        ])->assertOk()->assertJsonPath('wager.payout', 200)->assertJsonPath('game.bot.id', $first);
        expect(DB::table('bot_funds')->sole()->balance)->toBe(500 - 100 * $round)
            ->and($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE - 500)
            ->and($player->refresh()->vietcoin_balance)->toBe(10000 + $round * 100);
    }
    $next = $this->postJson(route('games.chess.start'), $settings)->assertOk()->json('game');
    $new = $next['bot']['id'];
    expect($new)->not->toBe($first)
        ->and(DB::table('bot_funds')->whereNotNull('closed_at')->sole()->bot_id)->toBe($first)
        ->and(DB::table('bot_funds')->whereNull('closed_at')->sole()->bot_id)->toBe($new)
        ->and(DB::table('bot_entries')->where('kind', 'bot_grant')->pluck('delta')->all())->toBe([500, 500])
        ->and(VietcoinWager::findOrFail($next['id'])->bot_id)->toBe($new)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

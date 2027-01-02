<?php

use App\Arcade\GameBots;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Models\User;
use App\Models\VietcoinEntry;
use App\Poker\Cards;
use App\Poker\Hand;
use App\Poker\Pots;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

function pokerPlayers(int $count): array
{
    return array_map(fn ($id) => ['name' => "P$id", 'id' => $id, 'bot' => false], range(1, $count));
}

test('Hold’em ranks the best five including wheel, double trips, flush kickers and board ties', function () {
    expect(Cards::rank([48, 1, 6, 11, 12, 23, 34]))->toBe([4, 5, 0, 0, 0, 0])
        ->and(Cards::rank([48, 0, 4, 8, 12, 45, 49]))->toBe([8, 5, 0, 0, 0, 0])
        ->and(Cards::rank([20, 21, 22, 44, 45, 46, 1]))->toBe([6, 13, 7, 0, 0, 0])
        ->and(Cards::rank([0, 4, 16, 28, 32, 40, 45]))->toBe([5, 12, 10, 9, 6, 3])
        ->and(Cards::rank([16, 17, 18, 19, 21, 38, 49]))->toBe([7, 6, 14, 0, 0, 0])
        ->and(Cards::rank([0, 1, 4, 5, 8, 9, 48]))->toBe([2, 4, 3, 14, 0, 0])
        ->and(Cards::rank([0, 1, 32, 36, 40, 44, 48]))->toBe(Cards::rank([23, 11, 32, 36, 40, 44, 48]));
});

test('every higher Hold’em category beats the one below regardless of kicker count', function () {
    $previous = null;
    foreach ([
        [48, 45, 42, 39, 28],
        [0, 1, 6, 11, 16],
        [0, 1, 4, 5, 8],
        [0, 1, 2, 5, 9],
        [48, 1, 6, 11, 12],
        [0, 4, 8, 12, 20],
        [0, 1, 2, 4, 5],
        [0, 1, 2, 3, 4],
        [48, 0, 4, 8, 12],
    ] as $category => $cards) {
        $rank = Cards::rank($cards);
        expect($rank[0])->toBe($category);
        if ($previous !== null) {
            expect($rank > $previous)->toBeTrue();
        }
        $previous = $rank;
    }
});

test('two pair wins over one pair on the paired jack board', function () {
    $state = Hand::deal(pokerPlayers(2), 'computer', 0, 0)->store();
    $state['seats'][0]['cards'] = [31, 24]; // 9h 8s
    $state['seats'][1]['cards'] = [29, 41]; // 9c Qc
    $state['stock'] = [37, 42, 36, 9, 0]; // Jc Qd Js 4c 2s
    $hand = new Hand($state);
    $hand->play(0, 'all-in', 100 - 5);
    $hand->play(1, 'call', 90);
    expect($hand->store()['winner'])->toBe(1)
        ->and($hand->settlement()['awards'])->toBe([1 => 200])
        ->and($hand->view(0)['result']['net'])->toBe(-100);
});

test('heads up button posts small blind, acts first only before the flop and gets a fair showdown', function () {
    $hand = Hand::deal(pokerPlayers(2), 'online', 0, 0);
    expect(array_column($hand->store()['seats'], 'paid'))->toBe([5, 10])
        ->and($hand->actions()['raise'])->toBe(15);
    $hand->play(0, 'call');
    expect($hand->actions()['check'])->toBe(0)->and($hand->store()['board'])->toBe([]);
    foreach ([3, 4, 5] as $count) {
        $hand->play($hand->store()['turn'], 'check');
        expect($hand->view(0)['poker']['board'])->toHaveCount($count)
            ->and($hand->view(0)['seats'][1]['cards'])->toBeNull()
            ->and($hand->store()['turn'])->toBe(1);
        $hand->play(1, 'check');
    }
    $hand->play(0, 'check');
    expect($hand->view(0)['seats'][1]['cards'])->toHaveCount(2)
        ->and(array_sum($hand->settlement()['awards']))->toBe(20);
});

test('a full raise after a short all-in sets the next minimum increment', function () {
    foreach ([35, 40] as $last) {
        $hand = Hand::deal(pokerPlayers(4), 'online', 10, 1);
        $balances = [1 => 100, 2 => 100, 3 => 20, 4 => $last - 10];
        $hand->play(0, 'raise', 20, $balances);
        $hand->play(1, 'call', 20, $balances);
        $hand->play(2, 'all-in', 20, $balances);
        $hand->play(3, 'all-in', $last - 10, $balances);
        expect($hand->actions($balances)['raise'])->toBe($last - 20 + ($last - 25));
        // The last raise was itself full in these two cases.
    }
});
test('a short all-in only reopens after several incomplete raises', function () {
    foreach ([29, 30] as $last) {
        $hand = Hand::deal(pokerPlayers(4), 'online', 10, 1);
        $balances = [1 => 100, 2 => 100, 3 => 20, 4 => $last - 10];
        $hand->play(0, 'raise', 20, $balances);
        $hand->play(1, 'call', 20, $balances);
        $hand->play(2, 'all-in', 20, $balances);
        $hand->play(3, 'all-in', $last - 10, $balances);
        expect(isset($hand->actions($balances)['raise']))->toBe($last === 30);
        if ($last === 29) {
            expect(fn () => $hand->play(0, 'raise', 50, $balances))->toThrow(ValidationException::class);
        }
    }
});

test('split main and side pots trace every chip, with an odd chip left of the button and unmatched chips refunded', function () {
    $paid = [20, 40, 90, 40, 11];
    $split = Pots::split($paid, [1 => [3, 9], 2 => [1, 13], 0 => [3, 9]]);
    expect($split['awards'])->toBe([1 => 106, 0 => 45])->and($split['refunds'])->toBe([2 => 50]);
    foreach ($paid as $i => $amount) {
        expect(array_sum(array_column($split['sources'], $i)) + ($split['refunds'][$i] ?? 0))->toBe($amount);
    }
    foreach ($split['awards'] as $i => $amount) {
        expect(array_sum($split['sources'][$i]))->toBe($amount);
    }
});

test('the last player facing an all-in must decide before the board runs out, folded cards stay hidden', function () {
    $hand = Hand::deal(pokerPlayers(3), 'online', 0, 0);
    $hand->play(0, 'all-in', 100);
    $hand->play(1, 'fold');
    expect($hand->actions())->toBe(['fold' => 0, 'call' => 90, 'all-in' => 90])
        ->and($hand->view(2)['poker']['board'])->toBe([]);
    $hand->play(2, 'call', 90);
    expect($hand->view(0)['poker']['board'])->toHaveCount(5)
        ->and($hand->view(0)['seats'][1]['cards'])->toBeNull()
        ->and($hand->view(0)['seats'][2]['cards'])->toHaveCount(2)
        ->and($hand->pot())->toBe(205);
});

test('poker bot decisions cannot inspect opponents or the dealer stock', function () {
    $hand = Hand::deal([...pokerPlayers(1), ...GameBots::liengSeats(5, 'poker')], 'computer', 0, 4);
    $state = $hand->store();
    $state['stock'] = array_reverse($state['stock']);
    [$state['seats'][0]['cards'],$state['seats'][2]['cards']] = [$state['seats'][2]['cards'], $state['seats'][0]['cards']];
    expect($hand->computer())->toEqual((new Hand($state))->computer());
});

test('guest poker is private, rejects stale moves, and a five-bot practice game ends', function () {
    $this->get(route('games.poker.play'))->assertInertia(fn (Assert $p) => $p->where('poker', true));
    $this->getJson(route('games.poker.rooms.index'))->assertUnauthorized();
    $this->postJson(route('games.poker.start'), ['mode' => 'computer', 'stake' => 100])->assertUnprocessable();
    $game = $this->postJson(route('games.poker.start'), ['mode' => 'computer'])->assertOk()
        ->assertJsonCount(6, 'game.seats')->assertJsonCount(2, 'game.seats.0.cards')
        ->assertJsonPath('game.seats.1.cards', null)->assertJsonMissingPath('game.stock')
        ->assertJsonPath('game.pot', 15)->json('game');
    $state = session('poker.hand');
    expect(array_unique(array_merge($state['stock'], ...array_column($state['seats'], 'cards'))))->toHaveCount(17);
    $act = route('games.poker.act');
    $move = ['id' => $game['id'], 'version' => 0, 'action' => 'raise', 'amount' => 19];
    $this->postJson($act, $move)->assertUnprocessable();
    $game = $this->postJson($act, array_replace($move, ['amount' => 20]))->assertOk()->json('game');
    $this->postJson($act, $move)->assertConflict();
    while ($game['winner'] === null) {
        expect($game['version'])->toBeLessThan(100);
        $action = $game['computerTurn'] ? 'computer' : (isset($game['actions']['call']) ? 'call' : 'check');
        $game = $this->postJson($act, ['id' => $game['id'], 'version' => $game['version'], 'action' => $action, 'batch' => true])->assertOk()->json('game');
    }
    expect(array_sum(array_column($game['seats'], 'awarded')) + array_sum(array_column($game['seats'], 'returned')))->toBe($game['pot']);
});

test('funded poker locks five stakes per bot and charges only actual bets through accounting', function () {
    $admin = fundedSponsor();
    $user = User::factory()->create();
    $game = $this->actingAs($user)->postJson(route('games.poker.start'), ['mode' => 'computer', 'stake' => 100])
        ->assertOk()->assertJsonPath('game.pot', 150)->assertJsonPath('walletBalance', 10000)->json('game');
    expect(DB::table('bot_funds')->where('game', 'poker')->sum('held'))->toEqual(2500);
    $act = route('games.poker.act');
    $move = ['id' => $game['id'], 'version' => 0, 'action' => 'all-in', 'amount' => 10000];
    $game = $this->postJson($act, $move)->assertOk()->assertJsonPath('walletBalance', 0)->json('game');
    $this->postJson($act, $move)->assertConflict();
    expect(VietcoinEntry::where('kind', 'hold')->where('game', 'poker')->count())->toBe(1);
    $game = $this->postJson($act, ['id' => $game['id'], 'version' => $game['version'], 'action' => 'computer', 'batch' => true])->assertOk()->json('game');
    expect($game['winner'])->not->toBeNull()->and($game['seats'][0]['returned'])->toBeGreaterThanOrEqual(9500);
    $this->postJson(route('games.poker.leave'), ['id' => $game['id'], 'version' => $game['version']])->assertNoContent();
    expect($admin->refresh()->vietcoin_balance + $user->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE + 10000)
        ->and(app(VietcoinAccountant::class)->report()['findings'])->toBe([]);
    $this->assertDatabaseMissing('bot_funds', ['closed_at' => null]);
});

test('online poker players see only their own cards, reconnect and receive exact uncalled blinds', function () {
    $users = User::factory()->count(2)->create();
    $route = 'games.poker.rooms.';
    $code = $this->actingAs($users[0])->postJson(route($route.'create'), ['name' => 'Poker test', 'public' => true, 'stake' => 101])->assertCreated()->json('code');
    $this->actingAs($users[1])->postJson(route('games.lieng.rooms.join'), ['code' => $code, 'stake' => 101])->assertNotFound();
    $this->postJson(route($route.'join'), ['code' => $code, 'stake' => 101])->assertOk();
    foreach ($users as $user) {
        $this->actingAs($user)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 101])->assertOk();
    }
    $game = $this->actingAs($users[0])->postJson(route($route.'deal', $code))->assertOk()->json('game');
    $turn = $game['turn'];
    expect($users[$turn]->refresh()->vietcoin_balance)->toBe(9949)
        ->and($users[1 - $turn]->refresh()->vietcoin_balance)->toBe(9899);
    $this->actingAs($users[1])->postJson(route($route.'sync', $code))->assertOk()
        ->assertJsonPath('game.seats.0.cards', null)->assertJsonCount(2, 'game.seats.1.cards')->assertJsonPath('game.id', $game['id']);
    $this->actingAs($users[$turn])->postJson(route($route.'move', $code), ['id' => $game['id'], 'version' => 0, 'action' => 'fold'])
        ->assertOk()->assertJsonPath('game.seats.'.(1 - $turn).'.returned', 50)->assertJsonPath('game.showdown', false);
    expect($users[1 - $turn]->refresh()->vietcoin_balance)->toBe(10051)
        ->and(app(VietcoinAccountant::class)->report()['findings'])->toBe([]);
});

test('paid split pots use per-player entries, never duplicate payouts and preserve all cash', function () {
    $users = User::factory()->count(3)->create();
    $players = $users->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'bot' => false])->all();
    $state = Hand::deal($players, 'online', 100, 0)->store();
    $state['stock'] = [32, 36, 40, 44, 48];
    foreach ([0, 1, 2] as $seat) {
        $state['seats'][$seat]['cards'] = [$seat, $seat + 4];
    }
    $hand = new Hand($state);
    $wallet = app(Vietcoin::class);
    expect($wallet->holdLieng($hand, $users->modelKeys()))->toBeTrue();
    $wallet->playLieng($hand, 0, 'call', 100);
    $wallet->playLieng($hand, 1, 'fold', null);
    $wallet->playLieng($hand, 2, 'check', null);
    while ($hand->nextAt() === null) {
        $wallet->playLieng($hand, $hand->store()['turn'], 'check', null);
    }
    expect($hand->settlement()['awards'])->toBe([2 => 125, 0 => 125]);
    $wallet->finishLieng($hand);
    $wallet->finishLieng($hand);
    expect($users->fresh()->pluck('vietcoin_balance')->all())->toBe([10025, 9950, 10025])
        ->and(VietcoinEntry::where('game', 'poker')->where('kind', 'win')->pluck('delta')->all())->toBe([25, 25])
        ->and(app(VietcoinAccountant::class)->report()['findings'])->toBe([]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

test('poker deadlines check for free, fold unpaid bets and rotate the button on the next solo hand', function () {
    $this->freezeTime();
    $hand = Hand::deal(pokerPlayers(2), 'online', 0, 0);
    $hand->play(0, 'call');
    $this->travel(21)->seconds();
    expect($hand->expireTurn())->toBeTrue()->and($hand->store()['board'])->toHaveCount(3);
    $hand->play(1, 'raise', 10);
    $this->travel(21)->seconds();
    expect($hand->expireTurn())->toBeTrue()->and($hand->store()['winner'])->toBe(1);
    $game = $this->postJson(route('games.poker.start'), ['mode' => 'computer'])->assertOk()->json('game');
    $dealer = $game['dealer'];
    $game = $this->postJson(route('games.poker.act'), ['id' => $game['id'], 'version' => 0, 'action' => 'all-in', 'amount' => 100])->assertOk()->json('game');
    $game = $this->postJson(route('games.poker.act'), ['id' => $game['id'], 'version' => $game['version'], 'action' => 'computer', 'batch' => true])->assertOk()->json('game');
    $revision = ['id' => $game['id'], 'version' => $game['version']];
    $this->postJson(route('games.poker.next'), $revision)->assertConflict();
    $this->travel(11)->seconds();
    $this->postJson(route('games.poker.next'), $revision)->assertOk()->assertJsonPath('game.dealer', ($dealer + 1) % 6);
    $this->postJson(route('games.poker.leave'),$revision)->assertConflict();
});

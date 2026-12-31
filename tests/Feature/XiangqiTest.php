<?php

use App\Models\User;
use App\Xiangqi\Position;
use App\Xiangqi\XiangqiComputer;
use App\Xiangqi\XiangqiMatch;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @param array<string, string> $pieces */
function xiangqiBoard(array $pieces): string
{
    $board = str_repeat('.', 90);
    foreach ($pieces as $square => $piece) {
        $board[Position::index($square)] = $piece;
    }

    return $board;
}

test('Xiangqi enforces the palace, river, cannon screen, horse leg, elephant eye and facing generals', function () {
    $opening = new Position;
    expect($opening->legalMoves())->toHaveCount(44);

    $pieces = ['e0' => 'K', 'e9' => 'k', 'e3' => 'P', 'b2' => 'C', 'b5' => 'p', 'b7' => 'r', 'b8' => 'n',
        'g0' => 'N', 'g1' => 'P', 'c3' => 'E', 'c5' => 'P'];
    $position = new Position(xiangqiBoard($pieces));
    $moves = $position->legalMoves();
    $allows = fn (string $from, string $to): bool => in_array([Position::index($from), Position::index($to)], $moves, true);

    expect($allows('b2', 'b7'))->toBeTrue()
        ->and($allows('b2', 'b6'))->toBeFalse()
        ->and($allows('b2', 'b8'))->toBeFalse()
        ->and($allows('g0', 'h2'))->toBeFalse()
        ->and($allows('g0', 'e1'))->toBeTrue()
        ->and($allows('c3', 'a1'))->toBeFalse()
        ->and($allows('c3', 'e5'))->toBeFalse()
        ->and($allows('c3', 'e1'))->toBeTrue()
        ->and($allows('e0', 'f1'))->toBeFalse()
        ->and($allows('e0', 'd0'))->toBeTrue()
        ->and($allows('c5', 'd5'))->toBeTrue()
        ->and($allows('e3', 'f3'))->toBeFalse()
        ->and($allows('e3', 'e4'))->toBeTrue();

    $screen = new Position(xiangqiBoard(['e0' => 'K', 'e9' => 'k', 'e4' => 'R']));
    expect($screen->legalMoves())->not->toContain([Position::index('e4'), Position::index('f4')]);
});

test('Xiangqi previews match the confirmed board for movement and captures', function (string $from, string $to) {
    $match = new XiangqiMatch('preview', 'local', 'w');
    $before = $match->snapshot();
    $preview = collect($before['legalMoves'])->where('from', $from)->firstWhere('to', $to)['preview'];

    expect($match->play($from, $to))->toBeTrue();
    $after = $match->snapshot();
    expect(array_filter(array_replace($before['pieces'], $preview['pieces'])))->toEqual($after['pieces'])
        ->and($preview['turn'])->toBe($after['turn'])
        ->and($preview['captured'])->toBe($after['lastMove']['captured']);
})->with([['e3', 'e4'], ['b2', 'b9']]);

test('running out of legal moves loses even when the general is not in check', function () {
    $match = new XiangqiMatch('test', 'local', 'w');
    $state = $match->store();
    $state['board'] = xiangqiBoard(['e0' => 'K', 'e9' => 'k', 'd7' => 'R', 'f7' => 'R', 'a8' => 'R', 'e3' => 'P']);
    $state['repeats'] = [$state['board'].'w' => [0]];
    $match = XiangqiMatch::restore($state);

    expect($match->play('a8', 'b8'))->toBeTrue();
    expect($match->snapshot())->toMatchArray(['status' => 'stalemate', 'winner' => 'w', 'check' => null]);
});

test('a checkmate reports the winning side and attacked general', function () {
    $state = (new XiangqiMatch('test', 'local', 'w'))->store();
    $state['board'] = xiangqiBoard(['e0' => 'K', 'e9' => 'k', 'd8' => 'R', 'f7' => 'R', 'a8' => 'R', 'e3' => 'P']);
    $state['repeats'] = [$state['board'].'w' => [0]];
    $match = XiangqiMatch::restore($state);

    expect($match->play('a8', 'a9'))->toBeTrue();
    expect($match->snapshot())->toMatchArray(['status' => 'checkmate', 'winner' => 'w', 'check' => 'e9']);
});

test('Xiangqi takes an immediate win even if the main engine is unavailable', function (bool $fallback) {
    if ($fallback) {
        config(['chess.socket' => storage_path('framework/missing-engine.sock')]);
    }
    $state = (new XiangqiMatch('mate', 'computer', 'b'))->store();
    $state['board'] = xiangqiBoard(['e0' => 'K', 'e9' => 'k', 'd8' => 'R', 'a8' => 'R', 'e3' => 'P']);
    $state['repeats'] = [$state['board'].'w' => [0]];
    $match = XiangqiMatch::restore($state);
    app(XiangqiComputer::class)->takeTurn($match);
    expect($match->snapshot()['winner'])->toBe('w')
        ->and($match->snapshot()['status'])->toBeIn(['checkmate', 'stalemate']);
})->with([true, false]);

test('a neutral third repetition draws and a side repeating every check loses', function () {
    $match = new XiangqiMatch('test', 'local', 'w');
    for ($i = 0; $i < 2; $i++) {
        foreach ([['a0', 'a1'], ['a9', 'a8'], ['a1', 'a0'], ['a8', 'a9']] as [$from, $to]) {
            expect($match->play($from, $to))->toBeTrue();
            $match = XiangqiMatch::restore($match->store());
        }
    }
    expect($match->snapshot())->toMatchArray(['status' => 'repetition', 'winner' => null]);

    $state = (new XiangqiMatch('test', 'local', 'w'))->store();
    $state['board'] = xiangqiBoard(['e0' => 'K', 'e9' => 'k', 'e3' => 'P', 'f7' => 'R']);
    $state['repeats'] = [$state['board'].'w' => [0]];
    $match = XiangqiMatch::restore($state);
    for ($i = 0; $i < 2; $i++) {
        foreach ([['f7', 'e7'], ['e9', 'f9'], ['e7', 'f7'], ['f9', 'e9']] as [$from, $to]) {
            expect($match->play($from, $to))->toBeTrue();
            $match = XiangqiMatch::restore($match->store());
        }
    }
    expect($match->snapshot())->toMatchArray(['status' => 'perpetual_check', 'winner' => 'b']);
});

test('solo Xiangqi plays server-validated moves and the computer plays red first when needed', function () {
    $this->get(route('games.xiangqi.play'))->assertInertia(fn (Assert $page) => $page
        ->component('xiangqi')->where('game.mode', 'computer')->where('game.turn', 'w')
        ->where('game.pieces.e0', 'wk')->where('game.pieces.e9', 'bk')
        ->has('game.pieces', 32)->has('game.legalMoves', 0)->where('needsStakeChoice', true));

    $id = $this->postJson(route('games.xiangqi.start'), ['mode' => 'local', 'color' => 'w'])
        ->assertOk()->json('game.id');
    $revision = ['id' => $id, 'version' => 0];
    $this->postJson(route('games.xiangqi.move'), $revision + ['from' => 'e3', 'to' => 'e5'])
        ->assertUnprocessable()->assertJsonValidationErrors('move');
    $this->postJson(route('games.xiangqi.move'), $revision + ['from' => 'e3', 'to' => 'e4'])
        ->assertOk()->assertJsonPath('game.version', 1)->assertJsonPath('game.pieces.e4', 'wp')
        ->assertJsonPath('frames.0.lastMove.to', 'e4');
    $this->postJson(route('games.xiangqi.move'), $revision + ['from' => 'e3', 'to' => 'e4'])->assertConflict();
    $this->getJson('/game-online/co-tuong/review')->assertNotFound();
    expect(session('xiangqi.match'))->not->toHaveKeys(['boards', 'history']);

    $this->postJson(route('games.xiangqi.start'), ['mode' => 'computer', 'color' => 'b'])
        ->assertOk()->assertJsonPath('game.playerColor', 'b')->assertJsonPath('game.turn', 'b')
        ->assertJsonPath('game.ply', 1)->assertJsonCount(1, 'frames');
});

test('a guest can win a Xiangqi match and the reward is saved for login', function () {
    $id = (string) Str::uuid();
    $state = (new XiangqiMatch($id, 'computer', 'w'))->store();
    $state['board'] = xiangqiBoard(['e0' => 'K', 'e9' => 'k', 'd7' => 'R', 'f7' => 'R', 'a8' => 'R', 'e3' => 'P']);
    $state['repeats'] = [$state['board'].'w' => [0]];
    $this->withSession(['xiangqi.match' => $state]);
    $this->postJson(route('games.xiangqi.move'), ['id' => $id, 'version' => 0, 'from' => 'a8', 'to' => 'b8'])
        ->assertOk()->assertJsonPath('game.winner', 'w')->assertJsonPath('guestReward', 500)
        ->assertSessionHas('vietcoin.guestReward', ['id' => $id, 'game' => 'xiangqi', 'amount' => 500]);
});

test('an authenticated Xiangqi room starts on mutual readiness and stays separate from other games', function () {
    $this->get(route('games.xiangqi.rooms.index'))->assertRedirect(route('login'));
    $this->postJson(route('games.xiangqi.rooms.create'))->assertUnauthorized();

    [$host, $guest] = User::factory()->count(2)->create();
    $this->actingAs($host);
    $room = $this->postJson(route('games.xiangqi.rooms.create'), ['name' => 'Kỳ đài', 'public' => true])
        ->assertCreated()->json();
    $code = $room['code'];
    $this->get(route('games.xiangqi.rooms.show', $code))->assertInertia(fn (Assert $page) => $page
        ->component('xiangqi')->where('room.status', 'waiting')->where('game.playerColor', 'w'));
    $id = $this->getJson(route('games.xiangqi.rooms.sync', $code))->assertOk()->json('game.id');
    $this->getJson(route('games.chess.rooms.sync', $code))->assertNotFound();

    $this->actingAs($guest)->get(route('games.xiangqi.rooms.index'))->assertInertia(fn (Assert $page) => $page
        ->component('xiangqi-rooms')->where('rooms.0.code', $code));
    $this->postJson(route('games.xiangqi.rooms.join'), ['code' => $code])->assertOk();
    $this->get(route('games.xiangqi.rooms.show', $code))->assertOk();
    $revision = ['id' => $id, 'version' => 0, 'ready' => true];
    $this->postJson(route('games.xiangqi.rooms.ready', $code), $revision)->assertJsonPath('room.status', 'ready');
    $this->actingAs($host)->postJson(route('games.xiangqi.rooms.ready', $code), $revision)
        ->assertJsonPath('room.status', 'playing');
    $this->postJson(route('games.xiangqi.rooms.move', $code), $revision + ['from' => 'e3', 'to' => 'e4'])
        ->assertOk()->assertJsonPath('game.turn', 'b');
    $this->actingAs($guest)->getJson(route('games.xiangqi.rooms.sync', $code))
        ->assertOk()->assertJsonPath('game.pieces.e4', 'wp')->assertJsonPath('game.playerColor', 'b');
});

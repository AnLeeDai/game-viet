<?php

use App\Models\ChessRoom;
use App\Models\User;
use App\Pool\PoolComputer;
use App\Pool\PoolMatch;
use App\Pool\PoolPhysics;
use Inertia\Testing\AssertableInertia as Assert;
use Random\Engine\Mt19937;
use Random\Randomizer;

test('guests play local pool and a fresh visit opens a new table', function () {
    $this->get(route('games.pool.play'))->assertInertia(fn (Assert $page) => $page
        ->component('pool')->where('game.mode', 'computer')->has('game.balls', 16));

    $game = $this->postJson(route('games.pool.start'), [
        'mode' => 'local', 'color' => 'w',
    ])->assertSuccessful()->json('game');

    $revision = ['id' => $game['id'], 'version' => 0];
    $this->postJson(route('games.pool.shot'), $revision + ['angle' => 0, 'power' => 101])
        ->assertUnprocessable();
    $this->postJson(route('games.pool.shot'), $revision + ['angle' => 0, 'power' => 100])
        ->assertOk()->assertJsonPath('game.version', 1)->assertJsonCount(1, 'game.last.pocketed')
        ->assertJsonPath('game.groups.w', null)->assertJsonPath('frames.0.version', 1)
        ->assertJsonPath('frames.0.sounds.0.1', 'cue');
    $this->postJson(route('games.pool.shot'), $revision + ['angle' => 20, 'power' => 80])
        ->assertConflict()->assertJsonPath('game.version', 1);

    $this->get(route('games.pool.play'))->assertInertia(fn (Assert $page) => $page
        ->component('pool')->where('game.version', 0)->where('game.mode', 'computer')->has('game.balls', 16));
    $this->get(route('games.pool.rooms.index'))->assertRedirect(route('login'));
    $this->postJson(route('games.pool.rooms.create'), ['name' => 'Bi-a online', 'public' => true])
        ->assertUnauthorized();
});

test('the computer chooses and executes a shot only on its turn', function () {
    $game = $this->postJson(route('games.pool.start'), [
        'mode' => 'computer', 'color' => 'b',
    ])->assertOk()->assertJsonPath('game.computerTurn', true)->assertJsonMissingPath('game.level')->json('game');
    $revision = ['id' => $game['id'], 'version' => 0];

    $this->postJson(route('games.pool.shot'), $revision + ['angle' => 0, 'power' => 100])->assertUnprocessable();
    $this->postJson(route('games.pool.computer'), $revision)
        ->assertOk()->assertJsonPath('game.version', 1)->assertJsonPath('frames.0.version', 1);
    $this->postJson(route('games.pool.computer'), $revision)->assertConflict();
});

test('pool online uses private membership, mutual readiness, sync, a rematch and vacancy cleanup', function () {
    [$host, $guest, $outsider] = User::factory()->count(3)->create();
    $this->actingAs($host);
    $room = $this->postJson(route('games.pool.rooms.create'), ['name' => 'Bàn số 1', 'public' => false])
        ->assertCreated()->json();
    $code = $room['code'];
    $this->postJson(route('games.chess.rooms.join'), ['code' => $code])->assertNotFound();
    $this->get(route('games.chess.rooms.index'))->assertInertia(fn (Assert $page) => $page->has('mine', 0));
    $this->get(route('games.pool.rooms.index'))->assertInertia(fn (Assert $page) => $page
        ->component('pool-rooms')->has('mine', 1));
    $ownerPage = $this->get($room['href'])->assertInertia(fn (Assert $page) => $page->component('pool'))->viewData('page');
    $revision = ['id' => data_get($ownerPage, 'props.game.id'), 'version' => 0];
    $shot = $revision + ['angle' => 0, 'power' => 100];
    $this->postJson(route('games.pool.rooms.shot', $code), $shot)->assertUnprocessable();

    $this->actingAs($outsider)->postJson(route('games.pool.rooms.shot', $code), $shot)->assertForbidden();
    $this->actingAs($guest)->postJson(route('games.pool.rooms.join'), ['code' => $code])
        ->assertOk()->assertJsonPath('status', 'ready');
    $guestPage = $this->get($room['href'])->viewData('page');
    $this->postJson(route('games.pool.rooms.ready', $code), $revision + ['ready' => true])
        ->assertOk()->assertJsonPath('room.status', 'ready');
    $this->actingAs($host)->postJson(route('games.pool.rooms.ready', $code), $revision + ['ready' => true])
        ->assertOk()->assertJsonPath('room.status', 'playing');
    $this->actingAs($guest)->postJson(route('games.pool.rooms.shot', $code), $shot)->assertUnprocessable();
    $this->actingAs($host)->postJson(route('games.pool.rooms.shot', $code), $shot)->assertOk();
    expect(ChessRoom::where('code', $code)->firstOrFail()->match['motion'])->toBeNull();
    $this->actingAs($guest)->getJson(route('games.pool.rooms.sync', [
        'code' => $code, 'id' => $revision['id'], 'version' => 0, 'status' => 'playing',
    ]))->assertOk()->assertJsonPath('game.version', 1)->assertJsonPath('frames.0.version', 1)
        ->assertJsonPath('frames.0.sounds.0.1', 'cue');
    $finish = ['id' => $revision['id'], 'version' => 1];
    $this->postJson(route('games.pool.rooms.resign', $code), $finish)
        ->assertOk()->assertJsonPath('game.winner', 'w');
    $offer = $this->postJson(route('games.pool.rooms.rematch', $code), [
        'id' => $revision['id'], 'version' => 2, 'action' => 'offer',
    ])->assertOk()->json('room.rematch.id');
    $this->actingAs($host)->postJson(route('games.pool.rooms.rematch', $code), [
        'id' => $revision['id'], 'version' => 2, 'action' => 'accept', 'offer' => $offer,
    ])->assertOk()->assertJsonPath('game.version', 0)->assertJsonPath('game.playerColor', 'b');

    $this->postJson(route('games.pool.rooms.leave', $code), ['presence' => data_get($ownerPage, 'props.presence')])
        ->assertNoContent();
    $this->actingAs($guest)->postJson(route('games.pool.rooms.leave', $code), ['presence' => data_get($guestPage, 'props.presence')])
        ->assertNoContent();
    $this->assertDatabaseMissing('chess_rooms', ['code' => $code]);
});

test('pool wait expires after thirty minutes for occupants', function () {
    $this->actingAs(User::factory()->create());
    $code = $this->postJson(route('games.pool.rooms.create'), ['name' => 'Bàn chờ', 'public' => true])->json('code');
    $presence = data_get($this->get(route('games.pool.rooms.show', $code))->viewData('page'), 'props.presence');
    $this->travel(30)->minutes();
    $room = ChessRoom::where('code', $code)->firstOrFail();
    $room->presences()->whereKey($presence)->update(['expires_at' => now()->addSeconds(90)]);
    $this->getJson(route('games.pool.rooms.sync', ['code' => $code, 'presence' => $presence]))
        ->assertOk()->assertJsonPath('room.status', 'closed')->assertJsonPath('room.timedOut', true);
});

test('pool rules enforce ball in hand and resolve the eight ball using the pre-shot groups', function () {
    $match = new PoolMatch('rules', 'local', 'w');
    $state = $match->store();
    $state['breaking'] = false;
    $state['groups'] = ['w' => 'solid', 'b' => 'stripe'];
    $state['balls'] = [[0, 500.0, 240.0], [8, 500.0, 85.0], [10, 710.0, 320.0]];

    $winner = PoolMatch::restore($state);
    expect($winner->shoot(['angle' => -90.0, 'power' => 52.0]))->toBeTrue()
        ->and($winner->store()['winner'])->toBe('w');

    $state['balls'][] = [3, 600.0, 280.0];
    $loser = PoolMatch::restore($state);
    $loser->shoot(['angle' => -90.0, 'power' => 52.0]);
    expect($loser->store()['winner'])->toBe('b')
        ->and($loser->store()['last']['foul'])->toBe('wrongBall');

    $foul = PoolMatch::restore($state);
    $foul->shoot(['angle' => 180.0, 'power' => 10.0]);
    expect($foul->store()['ballInHand'])->toBeTrue()->and($foul->store()['turn'])->toBe('b')
        ->and($foul->shoot(['angle' => 0.0, 'power' => 60.0, 'x' => 710.0, 'y' => 320.0]))->toBeFalse()
        ->and($foul->shoot(['angle' => 0.0, 'power' => 60.0, 'x' => 500.0, 'y' => 320.0]))->toBeTrue();
});

test('the pool computer can line up a real pot based on the position', function () {
    $state = (new PoolMatch('computer', 'computer', 'w'))->store();
    $state['turn'] = 'b';
    $state['breaking'] = false;
    $state['groups'] = ['w' => 'solid', 'b' => 'stripe'];
    $state['balls'] = [[0, 495.0, 200.0], [3, 720.0, 330.0], [8, 280.0, 390.0], [10, 500.0, 83.0]];
    $match = PoolMatch::restore($state);
    $shot = PoolComputer::choose($match);
    $result = PoolPhysics::strike($state['balls'], $shot['angle'], $shot['power']);

    expect($result['first'])->toBe(10)->and($result['pocketed'])->toContain(10)
        ->and($match->foul($result))->toBeNull();
});

test('pool shot playback includes ordered contact, cushion and pocket events on the simulation clock', function () {
    $played = PoolPhysics::strike(PoolPhysics::rack(), 0, 100);
    $sounds = $played['sounds'];
    $times = array_column($sounds, 0);
    $ordered = $times;
    sort($ordered, SORT_NUMERIC);

    expect($times)->toBe($ordered)
        ->and($sounds[0])->toBe([0, 'cue', 235.0, 250.0, 1.0, 0])
        ->and(array_column($sounds, 1))->toContain('contact', 'cushion', 'pocket')
        ->and(max($times))->toBeLessThanOrEqual($played['duration'])
        ->and(count($played['frames']))->toBe(1 + (int) ceil($played['duration'] / PoolPhysics::FRAME_MS));
    expect(PoolPhysics::strike(PoolPhysics::rack(), 0, 100, record: false)['sounds'])->toBe([]);
});

test('pool randomizes the rack with the eight centered and one of each group in the rear corners', function () {
    $first = PoolPhysics::rack(new Randomizer(new Mt19937(193)));
    $second = PoolPhysics::rack(new Randomizer(new Mt19937(194)));

    foreach ([$first, $second] as $rack) {
        $numbers = array_column($rack, 0);
        sort($numbers);
        expect($numbers)->toBe(range(0, 15))
            ->and($rack[5][0])->toBe(8)
            ->and($rack[11][0] < 8)->not->toBe($rack[15][0] < 8);
    }

    expect($first)->not->toBe($second);
});

test('the pool computer plays around a blocking ball with a legal cushion shot', function () {
    $match = new PoolMatch('blocked', 'computer', 'w');
    $state = $match->store();
    $state['breaking'] = false;
    $state['turn'] = 'b';
    $state['groups'] = ['w' => 'solid', 'b' => 'stripe'];
    $state['balls'] = [[0, 250.0, 252.0], [3, 500.0, 250.0], [8, 690.0, 320.0], [10, 780.0, 248.0]];
    $match = PoolMatch::restore($state);
    $plan = PoolComputer::choose($match);
    $shot = PoolPhysics::strike($state['balls'], $plan['angle'], $plan['power']);

    expect($shot['first'])->toBe(10)
        ->and(array_column($shot['sounds'], 1))->toContain('cushion')
        ->and($match->foul($shot))->toBeNull();
});

test('the pool computer takes a winning eight instead of playing the other group', function () {
    $state = (new PoolMatch('eight', 'computer', 'w'))->store();
    $state['breaking'] = false;
    $state['turn'] = 'b';
    $state['groups'] = ['w' => 'stripe', 'b' => 'solid'];
    $state['balls'] = [[0, 495.0, 200.0], [8, 500.0, 83.0], [10, 280.0, 390.0]];
    $match = PoolMatch::restore($state);

    expect($match->shoot(PoolComputer::choose($match)))->toBeTrue()
        ->and($match->store()['winner'])->toBe('b')
        ->and($match->store()['reason'])->toBe('eight');
});

test('a player reproducing a bot shot gets the same legal placement, physics and result', function () {
    $state = (new PoolMatch('bot', 'computer', 'w'))->store();
    $state['turn'] = 'b';
    $state['breaking'] = false;
    $state['ballInHand'] = true;
    $state['groups'] = ['w' => 'solid', 'b' => 'stripe'];
    $state['balls'] = [[3, 720.0, 330.0], [8, 280.0, 390.0], [10, 500.0, 83.0]];
    $bot = PoolMatch::restore($state);
    $human = PoolMatch::restore(array_replace($state, ['mode' => 'local', 'id' => 'human', 'playerColor' => 'b']));
    expect($bot->table())->toBe($human->table())
        ->and($bot->table())->toHaveKeys(['balls', 'targets', 'group', 'otherGroup', 'breaking', 'ballInHand'])
        ->and($bot->table())->toHaveCount(6);
    $shot = PoolComputer::choose($bot);
    expect($shot['angle'])->toBe(round($shot['angle'], 1))
        ->and($shot['power'])->toBe(round($shot['power']))
        ->and($shot['power'])->toBeBetween(1, 100)
        ->and(PoolPhysics::canPlace($state['balls'], $shot['x'], $shot['y']))->toBeTrue()
        ->and($bot->shoot($shot))->toBeTrue()
        ->and($human->shoot($shot))->toBeTrue()
        ->and($bot->store()['last']['foul'])->toBeNull()
        ->and($bot->store()['last']['pocketed'])->toContain(10)
        ->and($bot->store()['last'])->toBe($human->store()['last'])
        ->and($bot->table())->toBe($human->table())
        ->and($bot->framesAfter(0))->toBe($human->framesAfter(0));
});

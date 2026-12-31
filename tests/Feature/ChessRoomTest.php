<?php

use App\Chess\ChessMatch;
use App\Models\ChessRoom;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

test('online pages and endpoints require an account while local chess is public', function () {
    $this->get(route('games.play', 'co-vua'))->assertOk();
    $this->get(route('games.chess.rooms.index'))->assertRedirect(route('login'));
    $code = 'ABCDEFG1';
    $invitation = route('games.chess.rooms.show', $code);
    $this->get($invitation)->assertRedirect(route('login'))->assertSessionHas('url.intended', $invitation);
    $this->getJson(route('games.chess.rooms.sync', $code))->assertUnauthorized();
    $this->postJson(route('games.chess.rooms.create'))->assertUnauthorized();
    $this->postJson(route('games.chess.rooms.join'))->assertUnauthorized();
    foreach (['ready', 'move', 'resign', 'rematch', 'leave', 'close'] as $action) {
        $this->postJson(route('games.chess.rooms.'.$action, $code))->assertUnauthorized();
    }
});

test('the lobby shows available public rooms and supports private invites', function () {
    $host = User::factory()->create();
    $guest = User::factory()->create();
    $public = $this->actingAs($host)->postJson(route('games.chess.rooms.create'), [
        'name' => 'Cờ cuối tuần', 'public' => true,
    ])->assertCreated()->json();
    $private = $this->postJson(route('games.chess.rooms.create'), [
        'name' => 'Phòng bạn bè', 'public' => false,
    ])->assertCreated()->json();

    $this->actingAs($guest)->get(route('games.chess.rooms.index'))->assertInertia(fn (Assert $page) => $page
        ->component('chess-rooms')
        ->has('rooms', 1)
        ->where('rooms.0.code', $public['code'])
        ->has('mine', 0));
    $this->get($private['href'])->assertRedirect(route('games.chess.rooms.index', ['ma' => $private['code']]));
    $this->getJson(route('games.chess.rooms.sync', $private['code']))->assertForbidden();

    $this->postJson(route('games.chess.rooms.join'), ['code' => strtolower($private['code'])])
        ->assertOk()->assertJsonPath('status', 'ready');
    $this->get($private['href'])->assertInertia(fn (Assert $page) => $page
        ->component('chess')
        ->where('game.mode', 'online')
        ->where('game.playerColor', 'b')
        ->has('game.legalMoves', 0));

    $this->actingAs(User::factory()->create())->postJson(route('games.chess.rooms.join'), ['code' => $private['code']])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
});

test('only room members can move and the server enforces turns and revisions', function () {
    $host = User::factory()->create();
    $opponent = User::factory()->create();
    $code = $this->actingAs($host)->postJson(route('games.chess.rooms.create'), [
        'name' => 'Phòng đấu', 'public' => true,
    ])->assertCreated()->json('code');

    $waiting = $this->getJson(route('games.chess.rooms.sync', $code))
        ->assertJsonPath('room.status', 'waiting')->assertJsonPath('game.legalMoves', [])->json('game');
    $whiteMove = ['id' => $waiting['id'], 'version' => 0, 'from' => 'e2', 'to' => 'e4'];
    $this->postJson(route('games.chess.rooms.move', $code), $whiteMove)->assertUnprocessable();

    $this->actingAs($opponent)->postJson(route('games.chess.rooms.join'), ['code' => $code])->assertOk();
    $this->postJson(route('games.chess.rooms.move', $code), $whiteMove)->assertUnprocessable();
    $this->actingAs(User::factory()->create())->postJson(route('games.chess.rooms.move', $code), $whiteMove)->assertForbidden();

    $ready = route('games.chess.rooms.ready', $code);
    $revision = ['id' => $waiting['id'], 'version' => 0, 'ready' => true];
    $this->actingAs($host)->get(route('games.chess.rooms.show', $code))->assertOk();
    $this->postJson($ready, $revision)->assertOk()
        ->assertJsonPath('room.status', 'ready')->assertJsonPath('room.ready.w', true)
        ->assertJsonPath('room.ready.b', false)->assertJsonPath('game.legalMoves', []);
    $this->postJson(route('games.chess.rooms.move', $code), $whiteMove)->assertUnprocessable();
    $this->actingAs($opponent)->get(route('games.chess.rooms.show', $code))->assertOk();
    $this->postJson($ready, $revision)->assertOk()
        ->assertJsonPath('room.status', 'playing')->assertJsonPath('game.legalMoves', []);

    $this->actingAs($host)->getJson(route('games.chess.rooms.sync', ['code' => $code, 'version' => 0, 'status' => 'waiting']))
        ->assertJsonCount(20, 'game.legalMoves')->assertJsonPath('room.status', 'playing');
    $this->postJson(route('games.chess.rooms.move', $code), $whiteMove)
        ->assertOk()->assertJsonPath('game.version', 1)
        ->assertJsonPath('game.legalMoves', [])->assertJsonPath('frames.0.lastMove.san', 'e4');
    $this->postJson(route('games.chess.rooms.move', $code), $whiteMove)
        ->assertConflict()->assertJsonPath('game.version', 1);

    $this->actingAs($opponent)->getJson(route('games.chess.rooms.sync', $code))
        ->assertJsonPath('game.pieces.e4', 'wp')->assertJsonPath('game.playerColor', 'b');
    $this->getJson(route('games.chess.rooms.sync', ['code' => $code, 'version' => 1, 'status' => 'playing']))->assertNoContent();
    $this->getJson(route('games.chess.rooms.sync', $code).'?version=1&status=playing&ready=00&rematch=')->assertNoContent();

    $this->actingAs($host)->postJson(route('games.chess.rooms.resign', $code), [
        'id' => $waiting['id'], 'version' => 1,
    ])->assertOk()->assertJsonPath('room.status', 'finished')->assertJsonPath('game.winner', 'b');
    $this->actingAs($opponent)->getJson(route('games.chess.rooms.sync', $code))
        ->assertJsonPath('game.status', 'resigned')->assertJsonPath('game.version', 2);
});

test('an owner can close a waiting room and expired rooms cannot be joined', function () {
    $room = $this->actingAs(User::factory()->create())->postJson(route('games.chess.rooms.create'), [
        'name' => 'Phòng của khách', 'public' => true,
    ])->assertCreated()->json();
    $this->get($room['href'])->assertInertia(fn (Assert $page) => $page
        ->component('chess')
        ->where('room.status', 'waiting')
        ->where('game.playerColor', 'w'));
    $this->postJson(route('games.chess.rooms.close', $room['code']))
        ->assertOk()->assertJsonPath('room.status', 'closed');

    $expired = $this->postJson(route('games.chess.rooms.create'), [
        'name' => 'Phòng hết hạn', 'public' => true,
    ])->assertCreated()->json('code');
    ChessRoom::query()->where('code', $expired)->update(['created_at' => now()->subMinutes(31)]);
    $this->actingAs(User::factory()->create())->get(route('games.chess.rooms.index'))
        ->assertInertia(fn (Assert $page) => $page->has('rooms', 0));
    foreach ([$room['code'], $expired] as $code) {
        $this->postJson(route('games.chess.rooms.join'), ['code' => $code])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
    }
});

test('both room members can agree to replay in the same room with swapped colors', function () {
    $host = User::factory()->create();
    $opponent = User::factory()->create();
    $room = $this->actingAs($host)->postJson(route('games.chess.rooms.create'), [
        'name' => 'Phòng đấu lại', 'public' => false,
    ])->assertCreated()->json();
    $code = $room['code'];
    $sync = route('games.chess.rooms.sync', $code);
    $rematch = route('games.chess.rooms.rematch', $code);
    $gameId = $this->getJson($sync)->json('game.id');
    $this->actingAs($opponent)->postJson(route('games.chess.rooms.join'), ['code' => $code])->assertOk();
    $this->postJson($rematch, ['id' => $gameId, 'version' => 0, 'action' => 'offer'])->assertUnprocessable();
    $ready = route('games.chess.rooms.ready', $code);
    $this->get($room['href'])->assertOk();
    $this->postJson($ready, ['id' => $gameId, 'version' => 0, 'ready' => true])->assertOk();
    $this->actingAs($host)->get($room['href'])->assertOk();
    $this->postJson($ready, ['id' => $gameId, 'version' => 0, 'ready' => true])
        ->assertOk()->assertJsonPath('room.status', 'playing');

    $this->actingAs($host)->postJson(route('games.chess.rooms.resign', $code), ['id' => $gameId, 'version' => 0])
        ->assertOk()->assertJsonPath('game.version', 1);
    $finished = ['id' => $gameId, 'version' => 1];
    $offer = $this->postJson($rematch, $finished + ['action' => 'offer'])
        ->assertOk()->assertJsonPath('room.rematch.by', 'w')->json('room.rematch.id');
    $this->postJson($rematch, $finished + ['action' => 'offer'])
        ->assertOk()->assertJsonPath('room.rematch.id', $offer);
    $this->postJson($rematch, $finished + ['action' => 'accept', 'offer' => $offer])->assertForbidden();

    $this->actingAs($opponent)->getJson(route('games.chess.rooms.sync', ['code' => $code, 'version' => 1, 'status' => 'finished']))
        ->assertOk()->assertJsonPath('room.rematch.id', $offer);
    $this->postJson($rematch, $finished + ['action' => 'decline', 'offer' => $offer])
        ->assertOk()->assertJsonPath('room.rematch.status', 'declined');
    $second = $this->actingAs($host)->postJson($rematch, $finished + ['action' => 'offer'])
        ->assertOk()->json('room.rematch.id');
    expect($second)->not->toBe($offer);
    $this->postJson($rematch, $finished + ['action' => 'cancel', 'offer' => $second])
        ->assertOk()->assertJsonPath('room.rematch', null);
    $third = $this->postJson($rematch, $finished + ['action' => 'offer'])->assertOk()->json('room.rematch.id');

    $this->actingAs($opponent)->postJson($rematch, $finished + ['action' => 'accept', 'offer' => $second])
        ->assertConflict()->assertJsonPath('room.rematch.id', $third);
    $next = $this->postJson($rematch, $finished + ['action' => 'accept', 'offer' => $third])
        ->assertOk()->assertJsonPath('room.code', $code)->assertJsonPath('room.rematch', null)
        ->assertJsonPath('room.status', 'playing')->assertJsonPath('game.playerColor', 'w')
        ->assertJsonPath('game.version', 0)->assertJsonCount(20, 'game.legalMoves')->json('game.id');
    expect($next)->not->toBe($gameId);

    $this->actingAs($host)->getJson(route('games.chess.rooms.sync', [
        'code' => $code, 'id' => $gameId, 'version' => 0, 'status' => 'playing',
    ]))->assertOk()->assertJsonPath('game.id', $next)
        ->assertJsonPath('game.playerColor', 'b')->assertJsonPath('game.legalMoves', []);
    $this->postJson($rematch, $finished + ['action' => 'offer'])->assertConflict()->assertJsonPath('game.id', $next);
});

test('scheduled pruning deletes only stale rooms', function () {
    $room = function (int $waitingMinutes, ?int $idleHours = null, ?int $closedMinutes = null) {
        $match = new ChessMatch((string) Str::uuid(), 'online', 'w');
        if ($idleHours !== null) {
            $match->resign($match->position(), 'b');
        }

        $room = ChessRoom::query()->create([
            'code' => Str::upper(Str::random(8)), 'name' => 'Phòng thử', 'is_public' => true,
            'white_player' => 'user:1', 'match' => $match->store(),
        ]);
        ChessRoom::query()->whereKey($room->getKey())->update([
            'created_at' => now()->subMinutes($waitingMinutes),
            'updated_at' => now()->subHours($idleHours ?? 0),
            'closed_at' => $closedMinutes === null ? null : now()->subMinutes($closedMinutes),
            'black_player' => $idleHours === null ? null : 'user:2',
            'started_at' => $idleHours === null ? null : now()->subMinutes($waitingMinutes),
        ]);

        return $room;
    };

    $oldWaiting = $room(31);
    $oldClosed = $room(20, closedMinutes: 11);
    $oldFinished = $room(1600, 25);
    $recentWaiting = $room(29);
    $recentClosed = $room(20, closedMinutes: 9);
    $recentFinished = $room(1600, 2);
    $stillPlaying = $room(1600, 0);
    $stillPlaying->update(['match' => (new ChessMatch((string) Str::uuid(), 'online', 'w'))->store()]);

    $this->artisan('model:prune', ['--model' => [ChessRoom::class]])->assertExitCode(0);

    foreach ([$oldWaiting, $oldClosed, $oldFinished] as $deleted) {
        $this->assertModelMissing($deleted);
    }
    foreach ([$recentWaiting, $recentClosed, $recentFinished, $stillPlaying] as $kept) {
        $this->assertModelExists($kept);
    }
    $this->actingAs(User::factory()->create());
    $this->get(route('games.chess.rooms.show', $oldWaiting->code))
        ->assertRedirect(route('games.chess.rooms.index'));
    $this->get(route('games.chess.rooms.index'))->assertInertia(fn (Assert $page) => $page
        ->where('roomUnavailable', true));
});

test('a room stays open for another tab and the last explicit departure deletes it', function () {
    $room = $this->actingAs(User::factory()->create())->postJson(route('games.chess.rooms.create'), [
        'name' => 'Kiểm tra rời phòng', 'public' => false,
    ])->assertCreated()->json();
    $code = $room['code'];
    $first = $this->get($room['href'])->inertiaProps('presence');
    $second = $this->get($room['href'])->inertiaProps('presence');
    expect($second)->not->toBe($first);

    $this->travel(15)->seconds();
    $this->getJson(route('games.chess.rooms.sync', [
        'code' => $code, 'presence' => $second, 'version' => 0, 'status' => 'waiting',
    ]))->assertNoContent();
    expect(ChessRoom::whereCode($code)->firstOrFail()->presences()->findOrFail($second)->expires_at->getTimestamp())
        ->toBeGreaterThan(now()->getTimestamp() + 80);

    $leave = route('games.chess.rooms.leave', $code);
    $this->postJson($leave, ['presence' => $first])->assertNoContent();
    $this->assertDatabaseHas('chess_rooms', ['code' => $code]);
    $this->postJson($leave, ['presence' => $second])->assertNoContent();
    $this->assertDatabaseMissing('chess_rooms', ['code' => $code]);
});

test('a browser reload can replace its departure lease and an empty room is pruned', function () {
    $room = $this->actingAs(User::factory()->create())->postJson(route('games.chess.rooms.create'), [
        'name' => 'Kiểm tra tải lại', 'public' => false,
    ])->assertCreated()->json();
    $code = $room['code'];
    $initial = $this->get($room['href'])->inertiaProps('presence');
    $leave = route('games.chess.rooms.leave', $code);
    $this->postJson($leave, ['presence' => $initial, 'defer' => '1'])->assertNoContent();
    $replacement = $this->get($room['href'])->inertiaProps('presence');
    $this->travel(7)->seconds();
    $this->artisan('model:prune', ['--model' => [ChessRoom::class]])->assertExitCode(0);
    $this->assertDatabaseHas('chess_rooms', ['code' => $code]);

    $this->postJson($leave, ['presence' => $replacement, 'defer' => '1'])->assertNoContent();
    $this->travel(7)->seconds();
    $this->artisan('model:prune', ['--model' => [ChessRoom::class]])->assertExitCode(0);
    $this->assertDatabaseMissing('chess_rooms', ['code' => $code]);
});

test('a joined room that still awaits readiness reports the waiting timeout', function () {
    $host = User::factory()->create();
    $opponent = User::factory()->create();
    $room = $this->actingAs($host)->postJson(route('games.chess.rooms.create'), [
        'name' => 'Kiểm tra thời gian chờ', 'public' => true,
    ])->assertCreated()->json();
    $this->get($room['href'])->assertOk();
    $this->actingAs($opponent)->postJson(route('games.chess.rooms.join'), ['code' => $room['code']])->assertOk();
    $this->get($room['href'])->assertOk();
    ChessRoom::query()->where('code', $room['code'])->update(['created_at' => now()->subMinutes(30)]);

    $this->getJson(route('games.chess.rooms.sync', $room['code']))
        ->assertOk()->assertJsonPath('room.status', 'closed')->assertJsonPath('room.timedOut', true)
        ->assertJsonPath('game.legalMoves', []);
});

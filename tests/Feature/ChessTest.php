<?php

use App\Chess\ChessComputer;
use App\Chess\ChessMatch;
use Inertia\Testing\AssertableInertia as Assert;

test('a guest can play and resume a local match', function () {
    $game = $this->postJson(route('games.chess.start'), [
        'mode' => 'local', 'color' => 'w',
    ])->assertOk()->json('game');
    $revision = ['id' => $game['id'], 'version' => $game['version']];

    $this->postJson(route('games.chess.move'), $revision + ['from' => 'e2', 'to' => 'e5'])
        ->assertUnprocessable()->assertJsonValidationErrors('move');

    $this->postJson(route('games.chess.move'), $revision + ['from' => 'e2', 'to' => 'e4'])
        ->assertOk()
        ->assertJsonPath('game.version', 1)
        ->assertJsonPath('game.turn', 'b')
        ->assertJsonPath('game.pieces.e4', 'wp')
        ->assertJsonMissingPath('game.pieces.e2')
        ->assertJsonPath('frames.0.lastMove.san', 'e4');

    $this->postJson(route('games.chess.move'), $revision + ['from' => 'e7', 'to' => 'e5'])
        ->assertConflict()->assertJsonPath('game.version', 1);

    $this->getJson('/game-online/co-vua/review')->assertNotFound();
    $this->get('/game-online/co-vua/pgn')->assertNotFound();
    expect(session('chess.match'))->not->toHaveKeys(['positions', 'moves']);

    $this->postJson(route('games.chess.resign'), ['id' => $game['id'], 'version' => 1])
        ->assertOk()
        ->assertJsonPath('game.version', 2)
        ->assertJsonPath('game.status', 'resigned')
        ->assertJsonPath('game.winner', 'w')
        ->assertJsonPath('game.legalMoves', []);

    $this->get(route('games.play', 'co-vua'))->assertInertia(fn (Assert $page) => $page
        ->component('chess')->where('game.version', 0)->where('needsStakeChoice', true)
        ->where('game.id', fn (string $id) => $id !== $game['id']));

});

test('chess previews match the confirmed board including special moves', function (string $fen, string $from, string $to, ?string $promotion) {
    $match = new ChessMatch('preview', 'local', 'w', $fen);
    $before = $match->snapshot();
    $selection = compact('from', 'to', 'promotion');
    $preview = collect($before['legalMoves'])->first(fn ($move) => array_intersect_key($move, $selection) === $selection)['preview'];

    expect($match->play($match->position(), $selection))->toBeTrue();
    $after = $match->snapshot();
    expect(array_filter(array_replace($before['pieces'], $preview['pieces'])))->toEqual($after['pieces'])
        ->and($preview['turn'])->toBe($after['turn'])
        ->and($preview['captured'])->toBe($after['lastMove']['captured'])
        ->and($preview['rook'])->toBe($after['lastMove']['rook']);
})->with([
    ['r3k2r/8/8/8/8/8/8/R3K2R w KQkq - 0 1', 'e1', 'g1', null],
    ['7k/8/8/3pP3/8/8/8/4K3 w - d6 0 2', 'e5', 'd6', null],
    ['7k/P7/8/8/8/8/8/4K3 w - - 0 1', 'a7', 'a8', 'q'],
]);

test('the server opens with white and replies without a difficulty selection', function () {
    $game = $this->postJson(route('games.chess.start'), [
        'mode' => 'computer', 'color' => 'b',
    ])->assertOk()
        ->assertJsonPath('game.turn', 'b')
        ->assertJsonMissingPath('game.level')
        ->assertJsonPath('game.version', 1)
        ->assertJsonPath('frames.0.lastMove.color', 'w')
        ->json('game');

    $this->postJson(route('games.chess.move'), [
        'id' => $game['id'], 'version' => 1, 'from' => 'e7', 'to' => 'e5',
    ])->assertOk()
        ->assertJsonPath('game.turn', 'b')
        ->assertJsonPath('game.version', 3)
        ->assertJsonMissingPath('game.history')
        ->assertJsonPath('frames.0.lastMove.san', 'e5')
        ->assertJsonPath('frames.0.lastMove.color', 'b')
        ->assertJsonPath('frames.1.lastMove.color', 'w');
});

test('the chess computer finishes a forced mate from either color', function (string $fen, string $player, string $winner) {
    $match = new ChessMatch('tactics', 'computer', $player, $fen);
    $position = $match->position();
    $move = app(ChessComputer::class)->choose($match, $position);

    expect($move)->not->toBeNull();
    expect($match->play($position, ['from' => $move->from, 'to' => $move->to, 'promotion' => $move->promotion]))->toBeTrue()
        ->and($match->snapshot()['status'])->toBe('checkmate')
        ->and($match->snapshot()['winner'])->toBe($winner);
})->with([
    ['7k/5Q2/6K1/8/8/8/8/8 w - - 0 1', 'b', 'w'],
    ['8/8/8/8/8/6k1/5q2/7K b - - 0 1', 'w', 'b'],
]);

test('the chess computer can return a legal move when the dedicated engine is unavailable', function () {
    config(['chess.engine_binary' => base_path('bin/missing-chess-engine')]);
    $match = new ChessMatch('fallback', 'computer', 'b');
    $position = $match->position();
    $move = app(ChessComputer::class)->choose($match, $position);

    expect($move)->not->toBeNull();
    expect($match->play($position, ['from' => $move->from, 'to' => $move->to, 'promotion' => $move->promotion]))->toBeTrue();
});

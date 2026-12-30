<?php

use App\Chess\ChessMatch;

test('castling moves both pieces and reports the rook movement', function () {
    $match = new ChessMatch('test', 'local', 'w', 'r3k2r/8/8/8/8/8/8/R3K2R w KQkq - 0 1');

    expect($match->play($match->position(), ['from' => 'e1', 'to' => 'g1', 'promotion' => null]))->toBeTrue();
    $frame = $match->snapshot();

    expect($frame['pieces']['g1'])->toBe('wk')
        ->and($frame['pieces']['f1'])->toBe('wr')
        ->and($frame['lastMove']['rook'])->toBe(['from' => 'h1', 'to' => 'f1']);
});

test('en passant removes the pawn behind the destination', function () {
    $match = new ChessMatch('test', 'local', 'w', '4k3/8/8/3pP3/8/8/8/4K3 w - d6 0 1');

    expect($match->play($match->position(), ['from' => 'e5', 'to' => 'd6', 'promotion' => null]))->toBeTrue();
    $frame = $match->snapshot();

    expect($frame['pieces']['d6'])->toBe('wp')
        ->and($frame['pieces'])->not->toHaveKey('d5')
        ->and($frame['lastMove']['captured'])->toBe('bp');
});

test('promotion requires the choice returned by the server', function () {
    $match = new ChessMatch('test', 'local', 'w', '4k3/P7/8/8/8/8/8/4K3 w - - 0 1');
    $position = $match->position();

    expect($match->play($position, ['from' => 'a7', 'to' => 'a8', 'promotion' => null]))->toBeFalse()
        ->and($match->ply())->toBe(0)
        ->and($match->play($position, ['from' => 'a7', 'to' => 'a8', 'promotion' => 'n']))->toBeTrue()
        ->and($match->snapshot()['pieces']['a8'])->toBe('wn')
        ->and($match->snapshot()['status'])->toBe('material');
});

test('checkmate determines the winner and finishes the match', function () {
    $match = new ChessMatch('test', 'local', 'w');

    foreach ([['f2', 'f3'], ['e7', 'e5'], ['g2', 'g4'], ['d8', 'h4']] as [$from, $to]) {
        expect($match->play($match->position(), compact('from', 'to') + ['promotion' => null]))->toBeTrue();
    }
    $game = $match->snapshot();

    expect($game['status'])->toBe('checkmate')
        ->and($game['winner'])->toBe('b')
        ->and($game['check'])->toBe('e1')
        ->and($game['legalMoves'])->toBe([])
        ->and($game['lastMove']['san'])->toBe('Qh4#');
});

test('three repetitions end a casual match in a draw', function () {
    $match = new ChessMatch('test', 'local', 'w');
    $cycle = [['g1', 'f3'], ['g8', 'f6'], ['f3', 'g1'], ['f6', 'g8']];

    foreach ([...$cycle, ...$cycle] as [$from, $to]) {
        expect($match->play($match->position(), compact('from', 'to') + ['promotion' => null]))->toBeTrue();
        $stored = json_decode(json_encode($match->store(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $match = ChessMatch::restore($stored);
    }

    expect($match->snapshot()['status'])->toBe('repetition')
        ->and($match->store())->not->toHaveKey('moves');
});

test('stalemate and fifty moves produce draws', function () {
    $stalemate = new ChessMatch('test', 'local', 'w', 'k7/8/1QK5/8/8/8/8/8 b - - 0 1');
    $fifty = new ChessMatch('test', 'local', 'w', '4k3/8/8/8/8/8/8/R3K3 w - - 99 1');

    expect($stalemate->snapshot()['status'])->toBe('stalemate')
        ->and($fifty->play($fifty->position(), ['from' => 'a1', 'to' => 'a2', 'promotion' => null]))->toBeTrue()
        ->and($fifty->snapshot()['status'])->toBe('fifty_move');
});

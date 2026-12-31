<?php

use App\Arcade\BoardEngine;

test('opening variety never overrides a forced, inferior or partially analysed line', function (string $score, string $extra) {
    $output = "info depth 12 seldepth 18 multipv 1 score cp 30 nodes 3300 pv e2e4 d7d5\n"
        ."info depth 12 seldepth 18 multipv 2 score {$score} nodes 3300 pv d2d4 g8f6\n"
        ."info depth 12 seldepth 18 multipv 3 score cp -20 nodes 3300 pv g1f3 d7d5\n"
        .$extra."bestmove e2e4 ponder d7d5\n";
    expect(BoardEngine::bestMove($output, BoardEngine::OPENING_LINES))->toBe('e2e4');
})->with([
    ['cp 17', ''],
    ['cp 25', ''],
    ['cp 30 lowerbound', ''],
    ['mate -1', ''],
    ['cp 28', "info depth 13 seldepth 20 multipv 1 score mate 3 nodes 8900 pv e2e4\n"],
    ['cp 28', "info depth 13 seldepth 20 multipv 1 score cp 40 upperbound nodes 8900 pv e2e4\n"],
]);

test('board engines require a final move, never a predicted opponent reply', function () {
    expect(BoardEngine::bestMove("info depth 18 score cp 0 pv e2e4\n", 1))->toBeNull()
        ->and(BoardEngine::bestMove("bestmove a7a8q ponder d8c8\n", 1))->toBe('a7a8q')
        ->and(BoardEngine::bestMove("bestmove i9i0 ponder c0e2\n", 1))->toBe('i9i0');
});

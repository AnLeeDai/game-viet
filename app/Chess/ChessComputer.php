<?php

namespace App\Chess;

use PChess\Chess\Board;
use PChess\Chess\Chess;
use PChess\Chess\Fen;
use PChess\Chess\Move;
use PChess\Chess\MoveGenerator;
use PChess\Chess\Position;

class ChessComputer
{
    private const VALUES = ['p' => 100, 'n' => 320, 'b' => 335, 'r' => 510, 'q' => 945, 'k' => 0];

    private const MATE = 30000;

    public function __construct(private readonly Stockfish $engine) {}

    public function choose(ChessMatch $match, Chess $chess): ?Move
    {
        $position = Fen::parse($chess->fen());
        $generator = new MoveGenerator;
        $moves = $this->ordered($generator->generate($position));
        if ($moves === []) {
            return null;
        }

        $uci = $this->engine->choose($match);
        foreach ($moves as $move) {
            if ($move->from.$move->to.($move->promotion ?? '') === $uci) {
                return $move;
            }
        }

        // The rules server can finish a turn if the UCI process is unavailable.
        if ($match->inStandardOpening()) {
            shuffle($moves);
            $moves = $this->ordered($moves);
        }
        $best = $moves[0];
        $deadline = hrtime(true) + 520_000_000;

        // Only use a depth once the engine has scored the entire root position.
        for ($depth = 1; $depth <= 5; $depth++) {
            $score = -self::MATE;
            $candidate = $best;
            foreach ($moves as $move) {
                $position->make($move);
                $reply = $this->search($position, $generator, $depth - 1, -self::MATE, -$score, $deadline, 1);
                $position->undo();

                if ($reply === null) {
                    return $best;
                }

                $value = -$reply;
                if ($value > $score) {
                    $score = $value;
                    $candidate = $move;
                }
            }

            $best = $candidate;
            if ($score >= self::MATE - $depth) {
                break;
            }

            usort($moves, fn (Move $left, Move $right) => ($right === $best) <=> ($left === $best));
        }

        return $best;
    }

    private function search(Position $position, MoveGenerator $generator, int $depth, int $alpha, int $beta, int|float $deadline, int $ply): ?int
    {
        if (hrtime(true) >= $deadline) {
            return null;
        }

        $moves = $generator->generate($position);
        if ($moves === []) {
            return $position->inCheck() ? -self::MATE + $ply : 0;
        }
        if ($position->halfMoves >= 100 || $position->board->hasInsufficientMaterial()) {
            return 0;
        }
        if ($depth === 0) {
            return $this->quiet($position, $generator, $moves, $alpha, $beta, $deadline, 2);
        }

        $score = -self::MATE;
        foreach ($this->ordered($moves) as $move) {
            $position->make($move);
            $reply = $this->search($position, $generator, $depth - 1, -$beta, -$alpha, $deadline, $ply + 1);
            $position->undo();
            if ($reply === null) {
                return null;
            }

            $score = max($score, -$reply);
            $alpha = max($alpha, $score);
            if ($alpha >= $beta) {
                break;
            }
        }

        return $score;
    }

    /** @param array<int, Move> $moves */
    private function quiet(Position $position, MoveGenerator $generator, array $moves, int $alpha, int $beta, int|float $deadline, int $remaining): ?int
    {
        if (hrtime(true) >= $deadline) {
            return null;
        }
        $checked = $position->inCheck();
        if ($moves === []) {
            return $checked ? -self::MATE + 10 : 0;
        }
        $static = $this->evaluate($position);
        if ($remaining === 0 || (! $checked && $static >= $beta)) {
            return $static;
        }

        $best = $checked ? -self::MATE : $static;
        $alpha = max($alpha, $best);
        foreach ($this->ordered($moves) as $move) {
            if (! $checked && $move->captured === null && $move->promotion === null) {
                continue;
            }

            $position->make($move);
            $reply = $this->quiet($position, $generator, $generator->generate($position), -$beta, -$alpha, $deadline, $remaining - 1);
            $position->undo();
            if ($reply === null) {
                return null;
            }
            $best = max($best, -$reply);
            $alpha = max($alpha, $best);
            if ($alpha >= $beta) {
                break;
            }
        }

        return $best;
    }

    private function evaluate(Position $position): int
    {
        $score = 0;
        $occupied = $position->board;
        foreach (Board::SQUARES as $index) {
            $piece = $occupied[$index];
            if ($piece === null) {
                continue;
            }

            $type = $piece->getType();
            $rank = Board::rank($index);
            $file = Board::file($index);
            $center = 14 - abs(2 * $file - 7) - abs(2 * $rank - 7);
            $advance = $piece->getColor() === 'w' ? 6 - $rank : $rank - 1;
            $placement = match ($type) {
                'p' => 6 * $advance + $center,
                'n', 'b' => 4 * $center,
                'q', 'r' => $center,
                default => -2 * $center,
            };
            $value = self::VALUES[$type] + $placement;
            $score += $piece->getColor() === $position->turn ? $value : -$value;
        }

        return $score;
    }

    /**
     * @param  array<int, Move>  $moves
     * @return list<Move>
     */
    private function ordered(array $moves): array
    {
        usort($moves, fn (Move $left, Move $right) => $this->priority($right) <=> $this->priority($left));

        return $moves;
    }

    private function priority(Move $move): int
    {
        $capture = $move->captured === null ? 0 : 10 * self::VALUES[$move->captured] - self::VALUES[$move->piece->getType()];
        $promotion = $move->promotion === null ? 0 : self::VALUES[$move->promotion];

        return $capture + $promotion;
    }
}

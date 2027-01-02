<?php

namespace App\Xiangqi;

use App\Arcade\BoardEngine;
use App\Arcade\BotPerformance;
use App\Arcade\GameBots;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessException;
use Symfony\Component\Process\Process;

final class XiangqiComputer
{
    private const MATE = 30000;

    private const VALUES = ['k' => 0, 'a' => 130, 'e' => 130, 'n' => 410, 'r' => 900, 'c' => 440, 'p' => 100];

    public function takeTurn(XiangqiMatch $match): void
    {
        if (! $match->computerTurn() || $match->statusAtCurrentPosition() !== 'playing') {
            return;
        }

        [$from, $to] = $this->choose($match);
        if (! $match->play(Position::square($from), Position::square($to))) {
            throw new RuntimeException('The Xiangqi computer did not return a legal move.');
        }
    }

    /** @return array{int, int} */
    private function choose(XiangqiMatch $match): array
    {
        $position = $match->position();
        $moves = $position->legalMoves();
        // On a losing run spend the same time searching one principal variation more deeply.
        $last = $match->store()['lastMove'];
        $lines = $match->ply() < 8 && ! ($last['check'] ?? false) && ($last['captured'] ?? null) === null
            && BotPerformance::focus(GameBots::opponent('xiangqi', $match->id, $match->botId)['id']) < 0.25
            ? BoardEngine::OPENING_LINES : 1;
        if (BoardEngine::enabled()) {
            $output = BoardEngine::search('xiangqi', $match->uciPosition(), $lines);

            return $this->engineMove($output ?? '', $lines, $moves) ?? $this->fallback($position, $moves);
        }

        if (function_exists('proc_open') && is_file(base_path('node_modules/xiaokuihua-engine-xiangqi/kuihuafish.wasm'))) {
            $process = new Process([
                Config::string('chess.node_binary'),
                base_path('scripts/xiangqi-engine.cjs'),
                $match->uciPosition(),
                (string) $lines,
            ], timeout: 3.5);
            try {
                if ($process->run() === 0) {
                    $choice = $this->engineMove($process->getOutput(), $lines, $moves);
                    if ($choice !== null) {
                        return $choice;
                    }
                }
            } catch (ProcessException) {
                // Fall back to a bounded server-side search.
            }
        }

        // Score legal replies locally if the engine process isn't available.
        return $this->fallback($position, $moves);
    }

    /**
     * @param  list<array{int, int}>  $legal
     * @return ?array{int, int}
     */
    private function engineMove(string $output, int $lines, array $legal): ?array
    {
        $choice = BoardEngine::bestMove($output, $lines);
        foreach ($legal as [$from, $to]) {
            if (Position::square($from).Position::square($to) === $choice) {
                return [$from, $to];
            }
        }

        return null;
    }

    /**
     * @param  list<array{int, int}>  $moves
     * @return array{int, int}
     */
    private function fallback(Position $position, array $moves): array
    {
        if ($moves === []) {
            throw new RuntimeException('No move available for the Xiangqi computer.');
        }

        $deadline = hrtime(true) + 480_000_000;
        $moves = $this->ordered($position, $moves);
        $best = $moves[0];
        // Complete a full root search before replacing the previous decision.
        // Prefer mate and stalemate over material, even when the engine is busy.
        for ($depth = 1; $depth <= 5; $depth++) {
            $score = -self::MATE;
            $candidate = $best;
            foreach ($moves as [$from, $to]) {
                $reply = $this->search($position->move($from, $to), $depth - 1, -self::MATE, -$score, $deadline, 1);
                if ($reply === null) {
                    return $best;
                }
                if (-$reply > $score) {
                    $score = -$reply;
                    $candidate = [$from, $to];
                }
                if ($score === self::MATE - 1) {
                    return $candidate;
                }
            }
            $best = $candidate;
            if ($score >= self::MATE - $depth) {
                break;
            }
            usort($moves, static fn (array $a, array $b): int => ($b === $best) <=> ($a === $best));
        }

        return $best;
    }

    private function search(Position $position, int $depth, int $alpha, int $beta, int|float $deadline, int $ply): ?int
    {
        if (hrtime(true) >= $deadline) {
            return null;
        }

        $moves = $position->legalMoves();
        if ($moves === []) {
            return -self::MATE + $ply;
        }

        // Finish short exchanges and check evasions beyond the normal horizon.
        $capturesOnly = $depth <= 0 && $position->check() === null;
        $best = -self::MATE;
        if ($capturesOnly || $depth <= -2) {
            $best = $this->evaluate($position, $position->turn);
            if ($depth <= -2 || $best >= $beta) {
                return $best;
            }
            $alpha = max($alpha, $best);
            $moves = array_values(array_filter($moves, static fn (array $move): bool => $position->board[$move[1]] !== '.'));
        }

        foreach ($this->ordered($position, $moves) as [$from, $to]) {
            $reply = $this->search($position->move($from, $to), $depth - 1, -$beta, -$alpha, $deadline, $ply + 1);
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

    /**
     * @param  list<array{int, int}>  $moves
     * @return list<array{int, int}>
     */
    private function ordered(Position $position, array $moves): array
    {
        $values = [];
        foreach ($moves as [$from, $to]) {
            $target = strtolower($position->board[$to]);
            $values[] = $target === '.' ? 0 : 10 * self::VALUES[$target] - self::VALUES[strtolower($position->board[$from])];
        }
        array_multisort($values, SORT_DESC, $moves);

        return $moves;
    }

    private function evaluate(Position $position, string $color): int
    {
        $score = 0;
        foreach (str_split($position->board) as $index => $piece) {
            if ($piece === '.') {
                continue;
            }
            $side = Position::side($piece);
            $kind = strtolower($piece);
            $rank = intdiv($index, 9);
            $advance = $side === 'w' ? $rank : 9 - $rank;
            $center = 4 - abs($index % 9 - 4);
            $value = self::VALUES[$kind] + match ($kind) {
                'p' => $advance * 5 + $center * 2 + ($advance >= 5 ? 35 : 0),
                'n', 'c', 'r' => $advance * 2 + $center * 3,
                default => 0,
            };
            $score += $side === $color ? $value : -$value;
        }

        return $score;
    }
}

<?php

namespace App\Xiangqi;

use App\Arcade\BoardEngine;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessException;
use Symfony\Component\Process\Process;

final class XiangqiComputer
{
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
        $opening = $match->ply() < 8;
        if (BoardEngine::enabled()) {
            $output = BoardEngine::search('xiangqi', $match->uciPosition(), $opening ? 4 : 1);

            return $this->engineMove($output ?? '', $opening, $moves) ?? $this->fallback($position, $moves);
        }

        if (function_exists('proc_open') && is_file(base_path('node_modules/xiaokuihua-engine-xiangqi/kuihuafish.wasm'))) {
            $process = new Process([
                Config::string('chess.node_binary'),
                base_path('scripts/xiangqi-engine.cjs'),
                $match->uciPosition(),
                $opening ? '4' : '1',
            ], timeout: 3.5);
            try {
                if ($process->run() === 0) {
                    $choice = $this->engineMove($process->getOutput(), $opening, $moves);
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
    private function engineMove(string $output, bool $opening, array $legal): ?array
    {
        $moves = [];
        foreach ($legal as [$from, $to]) {
            $moves[Position::square($from).Position::square($to)] = [$from, $to];
        }

        if (! preg_match('/^bestmove ([a-i][0-9][a-i][0-9])\b/m', $output, $best)) {
            return null;
        }
        $choice = $moves[$best[1]] ?? null;
        if (! $opening || $choice === null) {
            return $choice;
        }

        $depths = [];
        preg_match_all('/^info depth (\d+) .*?\bmultipv (\d+) score cp (-?\d+)(?!\d)(?! (?:upperbound|lowerbound)).*?\bpv ([a-i][0-9][a-i][0-9])\b/m',
            $output, $scores, PREG_SET_ORDER);
        foreach ($scores as [, $depth, $rank, $score, $move]) {
            if (isset($moves[$move])) {
                $depths[(int) $depth][(int) $rank] = [(int) $score, $move];
            }
        }
        krsort($depths);
        foreach ($depths as $depth => $variations) {
            if ($depth < 7 || count($variations) < 4 || ($variations[1][1] ?? null) !== $best[1]) {
                continue;
            }
            [$top] = $variations[1];
            if (abs($top) > 105) {
                break;
            }
            $choices = [$choice];
            foreach ($variations as $rank => [$score, $move]) {
                if ($rank > 1 && $top - $score <= 22) {
                    $choices[] = $moves[$move];
                }
            }

            return $choices[array_rand($choices)];
        }

        return $choice;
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

        $deadline = hrtime(true) + 420_000_000;
        $scores = [];
        foreach ($moves as [$from, $to]) {
            $next = $position->move($from, $to);
            $scores[] = [$this->evaluate($next, $position->turn), $from, $to];
        }
        rsort($scores);
        [, $bestFrom, $bestTo] = $scores[0];
        $bestScore = -PHP_INT_MAX;
        foreach ($scores as [$static, $from, $to]) {
            $next = $position->move($from, $to);
            $replies = $next->legalMoves();
            if ($replies === []) {
                return [$from, $to];
            }
            $worst = $static;
            foreach ($replies as [$replyFrom, $replyTo]) {
                $worst = min($worst, $this->evaluate($next->move($replyFrom, $replyTo), $position->turn));
                if ($worst <= $bestScore) {
                    break;
                }
            }
            if ($worst > $bestScore) {
                [$bestFrom, $bestTo, $bestScore] = [$from, $to, $worst];
            }
            if (hrtime(true) >= $deadline) {
                break;
            }
        }

        return [$bestFrom, $bestTo];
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

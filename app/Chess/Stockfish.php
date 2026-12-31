<?php

namespace App\Chess;

use App\Arcade\BoardEngine;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

final class Stockfish
{
    public function choose(ChessMatch $match): ?string
    {
        $native = Config::string('chess.engine_binary');
        $opening = $match->inStandardOpening();
        $lines = $opening ? 5 : 1;
        if ($native === '' && BoardEngine::enabled()) {
            $output = BoardEngine::search('chess', $match->uciPosition(), $lines);

            return $output === null ? null : $this->parse($output, $lines);
        }

        $wasm = base_path('node_modules/stockfish/bin/stockfish-18-lite-single.js');
        if (! function_exists('proc_open') || ($native === '' && ! is_file($wasm))) {
            return null;
        }

        $command = $native === ''
            ? [Config::string('chess.node_binary'), $wasm]
            : [$native];
        $input = new InputStream;
        $input->write("uci\nsetoption name Threads value 1\nsetoption name Hash value 16\n"
            ."setoption name MultiPV value {$lines}\n".$match->uciPosition()."\ngo movetime 490\n");
        $process = new Process($command, input: $input, timeout: 2.5);

        $stdout = '';
        try {
            $process->run(static function (string $stream, string $chunk) use ($input, &$stdout): void {
                if ($stream !== Process::OUT) {
                    return;
                }

                $stdout .= $chunk;
                if (preg_match('/^bestmove [^\r\n]+\r?\n/m', $stdout) && ! $input->isClosed()) {
                    $input->write("quit\n");
                    $input->close();
                }
            });
        } catch (RuntimeException) {
            return null;
        }

        return $this->parse($stdout, $lines);
    }

    private function parse(string $stdout, int $lines): ?string
    {
        if (! preg_match('/^bestmove ([a-h][1-8][a-h][1-8][qrbn]?)(?: |\r?$)/m', $stdout, $best)) {
            return null;
        }
        if ($lines === 1) {
            return $best[1];
        }

        return $this->openingMove($stdout, $best[1], $lines);
    }

    private function openingMove(string $output, string $best, int $lines): string
    {
        $depths = [];
        preg_match_all('/^info depth (\d+) .*?\bmultipv (\d+) score (cp|mate) (-?\d+)(?!\d)(?! (?:upperbound|lowerbound)).*?\bpv ([a-h][1-8][a-h][1-8][qrbn]?)\b/m', $output, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $depth, $rank, $type, $score, $move]) {
            $depths[(int) $depth][(int) $rank] = ['type' => $type, 'score' => (int) $score, 'move' => $move];
        }
        krsort($depths);
        foreach ($depths as $depth => $variations) {
            if ($depth < 7 || count($variations) < $lines || ($variations[1]['move'] ?? null) !== $best) {
                continue;
            }
            $top = $variations[1];
            if ($top['type'] !== 'cp' || abs($top['score']) > 105) {
                return $best;
            }

            $choices = [$best, $best];
            foreach ($variations as $rank => $candidate) {
                if ($rank > 1 && $candidate['type'] === 'cp' && $top['score'] - $candidate['score'] <= 22) {
                    $choices[] = $candidate['move'];
                }
            }

            return $choices[array_rand($choices)];
        }

        return $best;
    }
}

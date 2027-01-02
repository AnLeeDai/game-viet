<?php

namespace App\Chess;

use App\Arcade\BoardEngine;
use App\Arcade\BotPerformance;
use App\Arcade\GameBots;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

final class Stockfish
{
    public function choose(ChessMatch $match): ?string
    {
        $native = Config::string('chess.engine_binary');
        $last = $match->store()['lastMove'];
        $opening = $match->inStandardOpening() && ($last['captured'] ?? null) === null
            && ! str_contains($last['san'] ?? '', '+');
        // On a losing run spend the same time searching one principal variation more deeply.
        $lines = $opening && BotPerformance::focus(GameBots::opponent('chess', $match->id, $match->botId)['id']) < 0.25
            ? BoardEngine::OPENING_LINES : 1;
        if ($native === '' && BoardEngine::enabled()) {
            $output = BoardEngine::search('chess', $match->uciPosition(), $lines);

            return $output === null ? null : BoardEngine::bestMove($output, $lines);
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

        return BoardEngine::bestMove($stdout, $lines);
    }
}

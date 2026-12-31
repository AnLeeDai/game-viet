<?php

namespace App\Arcade;

use Illuminate\Support\Facades\Config;

final class BoardEngine
{
    public const OPENING_LINES = 3;

    public static function enabled(): bool
    {
        return Config::string('chess.socket') !== '';
    }

    public static function search(string $game, string $position, int $lines): ?string
    {
        $socket = @stream_socket_client('unix://'.Config::string('chess.socket'), timeout: 0.1);
        if ($socket === false) {
            return null;
        }

        try {
            // Allow two other PHP workers to finish their searches first.
            $deadline = (int) (microtime(true) * 1000) + 1250;
            $command = "{$game} {$lines} {$deadline} {$position}\n";
            stream_set_timeout($socket, 2);
            if (@fwrite($socket, $command) !== strlen($command)) {
                return null;
            }

            $output = @stream_get_contents($socket, 65536);

            return is_string($output) && str_contains($output, 'bestmove ') ? $output : null;
        } finally {
            fclose($socket);
        }
    }

    // Consider variety only at the latest scored depth. A partial search,
    // tactical advantage or forced mate always uses the engine's best move.
    public static function bestMove(string $output, int $lines): ?string
    {
        if (! preg_match('/^bestmove ([a-i][0-9][a-i][0-9][qrbn]?)\b/m', $output, $best)) {
            return null;
        }
        if ($lines === 1) {
            return $best[1];
        }

        $depth = 0;
        $variations = [];
        preg_match_all('/^info depth (\d+) .*?\bmultipv (\d+) score (cp|mate) (-?\d+)( upperbound| lowerbound)?.*?\bpv ([a-i][0-9][a-i][0-9][qrbn]?)\b/m',
            $output, $scores, PREG_SET_ORDER);
        foreach ($scores as [, $current, $rank, $type, $score, $bound, $move]) {
            if ((int) $current < $depth) {
                continue;
            }
            if ((int) $current > $depth) {
                $depth = (int) $current;
                $variations = [];
            }
            $variations[(int) $rank] = [$move, $type === 'cp' && $bound === '' ? (int) $score : null];
        }
        $top = $variations[1][1] ?? null;
        if ($depth < 10 || count($variations) !== $lines || $top === null || abs($top) > 100 || $variations[1][0] !== $best[1]) {
            return $best[1];
        }
        $choices = [$best[1], $best[1]];
        foreach ($variations as $rank => [$move, $score]) {
            if ($rank > 1 && $score !== null && $score <= $top && $top - $score <= 4
                && ($top < 0 || $score >= 0)) {
                $choices[] = $move;
            }
        }

        return $choices[array_rand($choices)];
    }
}

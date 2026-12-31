<?php

namespace App\Arcade;

use Illuminate\Support\Facades\Config;

final class BoardEngine
{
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
            // Refuse stale work if another board has occupied the worker.
            $deadline = (int) (microtime(true) * 1000) + 300;
            $command = "{$game} {$lines} {$deadline} {$position}\n";
            stream_set_timeout($socket, 0, 980000);
            if (@fwrite($socket, $command) !== strlen($command)) {
                return null;
            }

            $output = @stream_get_contents($socket, 65536);

            return is_string($output) && str_contains($output, 'bestmove ') ? $output : null;
        } finally {
            fclose($socket);
        }
    }
}

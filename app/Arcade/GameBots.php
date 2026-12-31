<?php

namespace App\Arcade;

use InvalidArgumentException;

/** @phpstan-type Bot array{id: string, name: string} */
final class GameBots
{
    // These IDs identify seats, never users or wallets. Keep them stable for statements.
    public const ROSTERS = [
        'chess' => ['chess-1' => 'Bạch Mã', 'chess-2' => 'Hắc Hậu', 'chess-3' => 'Thành Đồng'],
        'xiangqi' => ['xiangqi-1' => 'Phi Pháo', 'xiangqi-2' => 'Hổ Tướng', 'xiangqi-3' => 'Xích Thố'],
        'pool' => ['pool-1' => 'Minh Cơ', 'pool-2' => 'Hải Băng', 'pool-3' => 'Tuấn Bi'],
        'lieng' => ['lieng-1' => 'An', 'lieng-2' => 'Bình', 'lieng-3' => 'Chi', 'lieng-4' => 'Duy', 'lieng-5' => 'Linh'],
    ];

    /** @return Bot */
    public static function opponent(string $game, string $matchId): array
    {
        // The server issues a random match UUID. Replaying a frame must not reroll the opponent.
        $roster = self::ROSTERS[$game] ?? throw new InvalidArgumentException('Unknown game.');
        $index = crc32($matchId) % count($roster);

        return ['id' => array_keys($roster)[$index], 'name' => array_values($roster)[$index]];
    }

    /** @return list<array{id: null, name: string, bot: true, botId: string}> */
    public static function liengSeats(int $count): array
    {
        if ($count < 0 || $count > count(self::ROSTERS['lieng'])) {
            throw new InvalidArgumentException('Invalid number of Liêng bots.');
        }
        $seats = [];
        foreach (array_slice(self::ROSTERS['lieng'], 0, $count) as $id => $name) {
            $seats[] = ['id' => null, 'name' => $name, 'bot' => true, 'botId' => $id];
        }

        return $seats;
    }

    public static function label(string $game, ?string $id): string
    {
        return $id === null ? 'Máy · Game Việt' : (self::ROSTERS[$game][$id] ?? $id).' · Máy';
    }
}

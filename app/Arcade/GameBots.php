<?php

namespace App\Arcade;

use InvalidArgumentException;

/** @phpstan-type Bot array{id: string, name: string} */
final class GameBots
{
    // These IDs identify seats, never users or wallets. Keep them stable for statements.
    public const ROSTERS = [
        'chess' => ['chess-1' => 'Mã Khai Cuộc', 'chess-2' => 'Hậu Đen', 'chess-3' => 'Vua Nhập Thành'],
        'xiangqi' => ['xiangqi-1' => 'Pháo Đầu', 'xiangqi-2' => 'Bình Phong Mã', 'xiangqi-3' => 'Xe Tuần Hà'],
        'pool' => ['pool-1' => 'Cơ Thủ Băng Dài', 'pool-2' => 'Bi Số Tám', 'pool-3' => 'Tay Cơ Ép Phê'],
        'lieng' => ['lieng-1' => 'Sáp Át', 'lieng-2' => 'Liêng Rồng', 'lieng-3' => 'Chín Nút', 'lieng-4' => 'Ba Tây', 'lieng-5' => 'Tố Cuối'],
        'phom' => ['phom-1' => 'Cạ Đôi', 'phom-2' => 'Hạ Chốt', 'phom-3' => 'Ù Tròn'],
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
    public static function liengSeats(int $count, string $game = 'lieng'): array
    {
        if ($count < 0 || $count > count(self::ROSTERS[$game])) {
            throw new InvalidArgumentException('Invalid number of card bots.');
        }
        $seats = [];
        foreach (array_slice(self::ROSTERS[$game], 0, $count) as $id => $name) {
            $seats[] = ['id' => null, 'name' => $name, 'bot' => true, 'botId' => $id];
        }

        return $seats;
    }

    public static function label(string $game, ?string $id): string
    {
        return $id === null ? 'Máy · Game Việt' : (self::ROSTERS[$game][$id] ?? $id).' · Máy';
    }
}

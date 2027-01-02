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
        'lieng' => ['lieng-1' => 'Sáp Át', 'lieng-2' => 'Liêng Rồng', 'lieng-3' => 'Chín Nút', 'lieng-4' => 'Ba Tây', 'lieng-5' => 'Tố Cuối', 'lieng-6' => 'Tố Ngược', 'lieng-7' => 'Bảy Đỏ', 'lieng-8' => 'Át Bích', 'lieng-9' => 'Sáp Chín', 'lieng-10' => 'Liêng Thượng'],
        'poker' => ['poker-1' => 'Át Đôi', 'poker-2' => 'Sảnh Rồng', 'poker-3' => 'Vua Cơ', 'poker-4' => 'Cù Lũ', 'poker-5' => 'Tay Tố', 'poker-6' => 'Đôi K', 'poker-7' => 'Tứ Quý', 'poker-8' => 'Thùng Phá Sảnh', 'poker-9' => 'Dòng Sông', 'poker-10' => 'Đầm Bích'],
        'phom' => ['phom-1' => 'Cạ Đôi', 'phom-2' => 'Hạ Chốt', 'phom-3' => 'Ù Tròn', 'phom-4' => 'Gửi Khéo', 'phom-5' => 'Câu Chốt', 'phom-6' => 'Ù Khan'],
    ];

    /** @return Bot */
    public static function opponent(string $game, string $matchId, ?string $botId = null): array
    {
        // The server issues a random match UUID. Replaying a frame must not reroll the opponent.
        $roster = self::ROSTERS[$game] ?? throw new InvalidArgumentException('Unknown game.');
        $index = crc32($matchId) % count($roster);

        $botId ??= array_keys($roster)[$index];

        return ['id' => $botId, 'name' => $roster[$botId]];
    }

    /**
     * @param  list<string>  $preferred
     * @return list<array{id: null, name: string, bot: true, botId: string}>
     */
    public static function liengSeats(int $count, string $game = 'lieng', array $preferred = []): array
    {
        if ($count < 0 || $count > ($game === 'phom' ? 3 : 5)) {
            throw new InvalidArgumentException('Invalid number of card bots.');
        }
        $seats = [];
        $order = array_unique([...$preferred, ...array_keys(self::ROSTERS[$game])]);
        foreach (array_slice($order, 0, $count) as $id) {
            $name = self::ROSTERS[$game][$id];
            $seats[] = ['id' => null, 'name' => $name, 'bot' => true, 'botId' => $id];
        }

        return $seats;
    }

    public static function label(string $game, ?string $id): string
    {
        return $id === null ? 'Máy · Game Việt' : (self::ROSTERS[$game][$id] ?? $id).' · Máy';
    }
}

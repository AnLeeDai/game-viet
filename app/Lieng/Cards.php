<?php

namespace App\Lieng;

final class Cards
{
    /** @return list<int> */
    public static function deck(): array
    {
        $deck = range(0, 51);
        for ($i = 51; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$deck[$i], $deck[$j]] = [$deck[$j], $deck[$i]];
        }

        return array_values($deck);
    }

    /**
     * The leading category and value determine the hand. Aces are high except in A-2-3.
     *
     * @param  array{int, int, int}  $cards
     * @return array{int, int, int}
     */
    public static function rank(array $cards): array
    {
        $high = max($cards);
        $ranks = array_map(fn (int $card): int => intdiv($card, 4) + 2, $cards);
        sort($ranks);
        [$low, $mid, $top] = $ranks;
        if ($low === $top) {
            return [3, $top, $high];
        }
        if ($ranks === [2, 3, 14]) {
            // Three is the high card in the low Liêng.
            return [2, 3, max(array_map(fn (int $card): int => intdiv($card, 4) === 1 ? $card : 0, $cards))];
        }
        if ($low + 1 === $mid && $mid + 1 === $top) {
            return [2, $top, $high];
        }
        if ($low >= 11 && $top < 14) {
            return [1, 0, $high];
        }

        return [0, array_sum(array_map(fn (int $rank): int => $rank === 14 ? 1 : ($rank >= 10 ? 0 : $rank), $ranks)) % 10, $high];
    }

    /** @param array{int, int, int} $cards */
    public static function label(array $cards): string
    {
        [$category, $value] = self::rank($cards);

        return match ($category) {
            3 => 'Sáp',
            2 => 'Liêng',
            1 => 'Ảnh',
            default => "{$value} điểm",
        };
    }
}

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
        // Sorting the three card IDs also orders their ranks and suit ties.
        sort($cards);
        $high = $cards[2];
        $low = intdiv($cards[0], 4) + 2;
        $mid = intdiv($cards[1], 4) + 2;
        $top = intdiv($high, 4) + 2;
        if ($low === $top) {
            return [3, $top, $high];
        }
        if ($low === 2 && $mid === 3 && $top === 14) {
            // Three is the high card in the low Liêng.
            return [2, 3, $cards[1]];
        }
        if ($low + 1 === $mid && $mid + 1 === $top) {
            return [2, $top, $high];
        }
        if ($low >= 11 && $top < 14) {
            return [1, 0, $high];
        }

        $points = [2 => 2, 3, 4, 5, 6, 7, 8, 9, 0, 0, 0, 0, 1];

        return [0, ($points[$low] + $points[$mid] + $points[$top]) % 10, $high];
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

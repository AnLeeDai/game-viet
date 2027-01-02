<?php

namespace App\Poker;

final class Cards
{
    /** @param list<int> $cards */
    public static function label(array $cards): string
    {
        $rank = self::rank($cards);

        return $rank[0] === 8 && $rank[1] === 14 ? 'Thùng phá sảnh lớn'
            : ['Mậu thầu', 'Một đôi', 'Hai đôi', 'Bộ ba', 'Sảnh', 'Thùng', 'Cù lũ', 'Tứ quý', 'Thùng phá sảnh'][$rank[0]];
    }

    /**
     * Each category has a fixed number of tiebreakers, in descending priority.
     * Suits never break a tie. Accept two hole cards plus zero to five community cards.
     *
     * @param  list<int>  $cards
     * @return non-empty-list<int>
     */
    public static function rank(array $cards): array
    {
        // PHP compares array lengths before their values. All categories must
        // have the same width so the category always outranks the kickers.
        return array_pad(self::components($cards), 6, 0);
    }

    /**
     * @param  list<int>  $cards
     * @return non-empty-list<int>
     */
    private static function components(array $cards): array
    {
        $counts = $suits = [];
        foreach ($cards as $card) {
            $rank = intdiv($card, 4) + 2;
            $counts[$rank] = ($counts[$rank] ?? 0) + 1;
            $suits[$card % 4][$rank] = true;
        }
        $flush = [];
        foreach ($suits as $ranks) {
            if (count($ranks) >= 5) {
                $flush = array_keys($ranks);
                rsort($flush);
                if ($high = self::straight($flush)) {
                    return [8, $high];
                }
            }
        }
        krsort($counts);
        $values = array_keys($counts);
        $pairs = $trips = [];
        foreach ($counts as $value => $count) {
            if ($count === 4) {
                return [7, $value, $values[0] === $value ? $values[1] : $values[0]];
            }
            if ($count === 3) {
                $trips[] = $value;
            }
            if ($count >= 2) {
                $pairs[] = $value;
            }
        }
        if ($trips && count($pairs) >= 2) {
            return [6, $trips[0], $pairs[0] === $trips[0] ? $pairs[1] : $pairs[0]];
        }
        if ($flush) {
            return [5, ...array_slice($flush, 0, 5)];
        }
        if ($high = self::straight($values)) {
            return [4, $high];
        }
        if ($trips) {
            return [3, $trips[0], ...array_slice(array_diff($values, $trips), 0, 2)];
        }
        if (count($pairs) >= 2) {
            $top = array_slice($pairs, 0, 2);

            return [2, ...$top, ...array_slice(array_diff($values, $top), 0, 1)];
        }
        if ($pairs) {
            return [1, $pairs[0], ...array_slice(array_diff($values, $pairs), 0, 3)];
        }

        return [0, ...array_slice($values, 0, 5)];
    }

    /** @param list<int> $values */
    private static function straight(array $values): int
    {
        if (($values[0] ?? null) === 14) {
            $values[] = 1;
        }
        $length = 0;
        $last = 0;
        foreach ($values as $value) {
            $length = $last === $value + 1 ? $length + 1 : 1;
            if ($length === 5) {
                return $value + 4;
            }
            $last = $value;
        }

        return 0;
    }
}

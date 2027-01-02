<?php

namespace App\Poker;

/**
 * @phpstan-type Settlement array{awards:array<int,int>,refunds:array<int,int>,sources:array<int,array<int,int>>}
 */
final class Pots
{
    /**
     * @param  list<int>  $paid
     * @param  array<int,non-empty-list<int>>  $ranks  Only live seats, clockwise from the button.
     * @return Settlement
     */
    public static function split(array $paid, array $ranks): array
    {
        $refunds = $awards = $sources = [];
        if (count($paid) < 2 || ! $ranks) {
            throw new \LogicException('No contestable pot.');
        }
        $highest = max($paid);
        $index = array_keys($paid, $highest, true)[0];
        $others = $paid;
        unset($others[$index]);
        $excess = $highest - max($others);
        if ($excess > 0) {
            $refunds[$index] = $excess;
            $paid[$index] -= $excess;
        }
        // A folded player's contribution never creates a new split or extra odd chip.
        $limits = array_unique(array_intersect_key($paid, $ranks));
        sort($limits);
        if (! $limits) {
            throw new \LogicException('Missing live contributions.');
        }
        $last = max($limits);
        $floor = 0;
        foreach ($limits as $limit) {
            $eligible = array_filter($ranks, fn ($rank, $i) => $paid[$i] >= $limit, ARRAY_FILTER_USE_BOTH);
            if (! $eligible) {
                throw new \LogicException('No eligible player for pot.');
            }
            $best = max($eligible);
            $winners = array_keys(array_filter($eligible, fn ($rank) => $rank === $best));
            // Dead chips above the last live stack fall into the last contestable pot.
            $top = $limit === $last ? max($paid) : $limit;
            $chips = array_map(fn ($value) => max(0, min($top, $value) - $floor), $paid);
            $floor = $top;
            $total = array_sum($chips);
            $share = intdiv($total, count($winners));
            $odd = $total % count($winners);
            $losers = array_diff_key($chips, array_flip($winners));
            foreach ($winners as $position => $to) {
                $award = $share + (int) ($position < $odd);
                if ($award === 0) {
                    continue;
                }
                $awards[$to] = ($awards[$to] ?? 0) + $award;
                if ($chips[$to] > 0) {
                    $sources[$to][$to] = ($sources[$to][$to] ?? 0) + $chips[$to];
                }
                $needed = $award - $chips[$to];
                foreach ($losers as $from => $available) {
                    $amount = min($needed, $available);
                    if ($amount > 0) {
                        $sources[$to][$from] = ($sources[$to][$from] ?? 0) + $amount;
                        $losers[$from] -= $amount;
                        $needed -= $amount;
                    }
                }
            }
        }

        return compact('awards', 'refunds', 'sources');
    }
}

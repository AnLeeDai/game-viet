<?php

namespace App\Phom;

/**
 * @phpstan-type Layout array{melds: list<list<int>>, dead: list<int>, score: int}
 */
final class Melds
{
    public static function rank(int $card): int
    {
        return intdiv($card, 4) + 1;
    }

    /**
     * Enumerate disjoint sets and runs. Each captured card needs its own meld.
     *
     * @param  list<int>  $cards
     * @param  list<int>  $taken
     * @return Layout|null
     */
    public static function best(array $cards, array $taken = []): ?array
    {
        sort($cards);
        $groups = [];
        foreach ($cards as $card) {
            $same[self::rank($card)][] = $card;
            $run = [$card];
            for ($next = $card + 4; in_array($next, $cards, true); $next += 4) {
                $run[] = $next;
                if (count($run) >= 3) {
                    $groups[] = $run;
                }
            }
        }
        foreach ($same ?? [] as $set) {
            if (count($set) >= 3) {
                $groups[] = $set;
            }
            if (count($set) === 4) {
                foreach ($set as $omit) {
                    $groups[] = array_values(array_diff($set, [$omit]));
                }
            }
        }
        $groups = array_values(array_filter($groups, fn (array $group): bool => count(array_intersect($group, $taken)) <= 1));

        return self::search($cards, $taken, $groups, [], count($cards) === 10);
    }

    /**
     * @param  list<int>  $cards
     * @param  list<int>  $taken
     * @param  list<list<int>>  $groups
     * @param  list<list<int>>  $melds
     * @return Layout|null
     */
    private static function search(array $cards, array $taken, array $groups, array $melds, bool $beforeDiscard): ?array
    {
        $best = null;
        if (! array_intersect($cards, $taken)) {
            $dead = $cards;
            $score = array_sum(array_map(self::rank(...), $dead));
            $best = compact('melds', 'dead', 'score');
        }
        foreach ($groups as $i => $group) {
            if (! array_diff($group, $cards)) {
                $choice = self::search(array_values(array_diff($cards, $group)), $taken, array_slice($groups, $i + 1), [...$melds, $group], $beforeDiscard);
                if ($choice && (! $best || self::priority($choice, $beforeDiscard) < self::priority($best, $beforeDiscard))) {
                    $best = $choice;
                }
            }
        }

        return $best;
    }

    /**
     * @param  Layout  $layout
     * @return array{bool,int,int}
     */
    private static function priority(array $layout, bool $beforeDiscard): array
    {
        $left = count($layout['dead']);

        return [$beforeDiscard && $left > 1, $layout['score'], $left];
    }

    /**
     * @param  list<int>  $cards
     * @param  list<int>  $taken
     * @return array<int,Layout>
     */
    public static function choices(array $cards, array $taken): array
    {
        $choices = [];
        foreach (array_diff($cards, $taken) as $card) {
            $layout = self::best(array_values(array_diff($cards, [$card])), $taken);
            if ($layout !== null) {
                $choices[$card] = $layout;
            }
        }

        return $choices;
    }
}

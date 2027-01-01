<?php

namespace App\Phom;

/**
 * @phpstan-type Layout array{melds: list<list<int>>, dead: list<int>, score: int, sent: array<int, list<int>>}
 */
final class Melds
{
    public static function rank(int $card): int
    {
        return intdiv($card, 4) + 1;
    }

    /** @param list<int> $group */
    private static function valid(array $group): bool
    {
        sort($group);
        if (self::rank($group[0]) === self::rank($group[count($group) - 1])) {
            return true;
        }
        foreach ($group as $i => $card) {
            if ($card !== $group[0] + 4 * $i) {
                return false;
            }
        }

        return true;
    }

    /**
     * Enumerate disjoint sets and runs. Each captured card needs its own meld.
     * The keys of the public groups also identify the destinations of gifts.
     *
     * @param  list<int>  $cards
     * @param  list<int>  $taken
     * @param  array<int,list<int>>  $table
     * @return Layout|null
     */
    public static function best(array $cards, array $taken = [], array $table = []): ?array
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

        // A card that fits a set and a run can unlock more cards on the run.
        // Assign to runs first, without changing their public destination keys.
        uasort($table, static fn (array $a, array $b): int => (self::rank($a[0]) === self::rank($a[1])) <=> (self::rank($b[0]) === self::rank($b[1])));

        return self::search($cards, $taken, $groups, [], $table, count($cards) === 10);
    }

    /**
     * @param  list<int>  $cards
     * @param  list<int>  $taken
     * @param  list<list<int>>  $groups
     * @param  list<list<int>>  $melds
     * @param  array<int,list<int>>  $table
     * @return Layout|null
     */
    private static function search(array $cards, array $taken, array $groups, array $melds, array $table, bool $beforeDiscard): ?array
    {
        $best = null;
        if (! array_intersect($cards, $taken)) {
            $dead = $cards;
            $sent = [];
            if ($melds && $table) {
                // Revisit skipped cards after extending a run, e.g. 3 then 2 on 4-5-6.
                do {
                    $before = count($dead);
                    foreach ($table as $target => $group) {
                        foreach ($dead as $i => $card) {
                            if (self::valid([...$group, ...($sent[$target] ?? []), $card])) {
                                $sent[$target][] = $card;
                                unset($dead[$i]);
                            }
                        }
                    }
                } while (count($dead) < $before);
            }
            $dead = array_values($dead);
            $score = array_sum(array_map(self::rank(...), $dead));
            $best = compact('melds', 'dead', 'score', 'sent');
        }
        foreach ($groups as $i => $group) {
            if (! array_diff($group, $cards)) {
                $choice = self::search(array_values(array_diff($cards, $group)), $taken, array_slice($groups, $i + 1), [...$melds, $group], $table, $beforeDiscard);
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
     * @param  array<int,list<int>>  $table
     * @return array<int,Layout>
     */
    public static function choices(array $cards, array $taken, array $table = []): array
    {
        $choices = [];
        foreach (array_diff($cards, $taken) as $card) {
            $layout = self::best(array_values(array_diff($cards, [$card])), $taken, $table);
            if ($layout !== null) {
                $choices[$card] = $layout;
            }
        }

        return $choices;
    }
}

<?php

namespace App\Phom;

/**
 * Only this bot's cards and public information cross the decision boundary.
 *
 * @phpstan-import-type Layout from Melds
 */
final readonly class Computer
{
    /**
     * @param  list<int>  $cards
     * @param  list<int>  $taken
     * @param  list<int>  $seen
     * @param  list<int>  $nextTaken
     * @param  array<int,list<int>>  $table
     */
    public function __construct(
        private array $cards, private array $taken, private array $seen, private array $nextTaken,
        private array $table, private bool $last, private float $focus
    ) {}

    public function take(int $card): bool
    {
        $after = Melds::best([...$this->cards, $card], [...$this->taken, $card]);
        if (! $after) {
            return false;
        }
        $before = Melds::best($this->cards, $this->taken);

        return $this->last || count($after['dead']) <= 1 || count($after['melds']) > count($before['melds'] ?? [])
            || $after['score'] <= ($before['score'] ?? 0);
    }

    private function link(int $a, int $b): int
    {
        if (Melds::rank($a) === Melds::rank($b)) {
            return 2;
        }

        return match (abs($a - $b)) {
            4 => 2, 8 => 1, default => 0
        };
    }

    /** @param Layout $layout */
    private function cost(int $card, array $layout): float
    {
        if (! $layout['dead']) {
            return -1000;
        }
        $risk = 0;
        foreach ($this->nextTaken as $public) {
            $risk += $this->link($card, $public);
        }
        $potential = 0;
        $unknown = array_diff(range(0, 51), $this->seen, $this->cards);
        foreach ($unknown as $possible) {
            $risk += $this->link($possible, $card) * 0.15;
            if (! $this->last) {
                $links = 0;
                foreach ($layout['dead'] as $dead) {
                    $links += $this->link($possible, $dead);
                }
                $potential += $links >= 3 ? 1 : 0;
            }
        }

        return $layout['score'] + (count($layout['dead']) * ($this->last ? 0 : 4))
            + ($layout['melds'] ? 0 : 100)
            + $risk * ($this->last ? 2 : 1) * $this->focus - $potential * 1.6;
    }

    public function discard(): int
    {
        $costs = [];
        foreach (Melds::choices($this->cards, $this->taken, $this->table) as $card => $layout) {
            $costs[$card] = $this->cost($card, $layout);
        }
        if ($costs === []) {
            throw new \LogicException('Missing legal discard');
        }
        $best = array_keys($costs, min($costs), true);

        return $best[random_int(0, count($best) - 1)];
    }
}

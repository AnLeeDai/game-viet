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

    // Count pairs of unseen cards that could turn a discard into an immediate meld.
    // Discards already out of play cannot complete a pair or a run.
    /** @param list<int> $available */
    private function completions(int $card, array $available): int
    {
        $remaining = count(array_filter($available, static fn (int $other): bool => $other !== $card && Melds::rank($other) === Melds::rank($card)));
        $pairs = intdiv($remaining * ($remaining - 1), 2);
        foreach ([[-8, -4], [-4, 4], [4, 8]] as [$a, $b]) {
            if (in_array($card + $a, $available, true) && in_array($card + $b, $available, true)) {
                $pairs++;
            }
        }

        return $pairs;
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
        $unknown = array_values(array_diff(range(0, 51), $this->seen, $this->cards));
        $risk += $this->completions($card, $unknown) * ($this->last ? 0.95 : 0.42);
        foreach ($unknown as $possible) {
            $risk += $this->link($possible, $card) * 0.15;
            if (! $this->last) {
                // Distinct live draws, without counting unrelated near misses.
                $potential += $this->completions($possible, $layout['dead']) > 0 ? 1 : 0;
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

<?php

namespace App\Lieng;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * One decision, with no reference to the deal, the other seats or any wallet.
 * "contest" is the part of the pot an opponent can win at the call price.
 *
 * @phpstan-type Opponent array{action: ?string, contest: int}
 */
final readonly class Computer
{
    private const SAMPLES = 1024;

    /**
     * @param  array{int, int, int}  $cards
     * @param  array<string, int>  $legal
     * @param  list<Opponent>  $opponents
     */
    public function __construct(
        private array $cards,
        private array $legal,
        private int $potAfterCall,
        private array $opponents,
    ) {}

    /** @return array{action: string, amount?: int} */
    public function choose(?Randomizer $random = null, float $focus = 0.0, float $aggression = 0.5): array
    {
        // Independent of the real shuffle and every other seat's simulations.
        $random ??= new Randomizer(new Xoshiro256StarStar);
        $equity = $this->equity($random);
        $call = $this->legal['call'] ?? 0;
        $cost = $call / $this->potAfterCall;
        $field = count($this->opponents) + 1;
        $edge = $equity - $cost;
        $variation = $random->getInt(-20, 20) / 1000;

        // Vary value bets, never pay a losing price just for variety.
        if ($call > 0 && $edge < 0.05 * $focus * min(1, 4 * $cost)) {
            return ['action' => 'fold'];
        }

        if (isset($this->legal['raise'], $this->legal['all-in'])) {
            $value = $equity + $variation >= max(0.38, 1.35 / $field, $cost + 0.15);
            $actions = array_column($this->opponents, 'action');
            $unopened = $call === 0 && ! array_intersect(['all-in', 'raise', 'call'], $actions);
            $checks = count(array_filter($actions, static fn ($move) => $move === 'check'));
            // Trap only if a player still has an opportunity to bet behind us.
            if ($unopened && $equity > 0.82 && in_array(null, $actions, true)
                && $random->getInt(1, 100) <= 26 - 14 * $aggression) {
                return ['action' => 'check'];
            }
            // Attack a checked pot more often in late position. Use the same
            // sizing for a steal and a thin value bet to avoid a fixed tell.
            $frequency = (5 + 10 * $aggression + 5 * $checks) * (1 - 0.4 * $focus);
            $bluff = ! $value && $unopened && $field <= 3 && $equity > 0.09
                && $this->legal['all-in'] > $this->potAfterCall * 0.75
                && $random->getInt(1, 100) <= $frequency;
            if ($value || $bluff) {
                $fraction = $bluff || $equity < 0.72
                    ? 0.36 + 0.16 * $aggression
                    : ($random->getInt(1, 100) <= 30 ? 0.38 : 0.68 + 0.21 * $aggression);
                $raise = $call + (int) round($this->potAfterCall * $fraction * $random->getInt(75, 110) / 100);
                $maximum = $this->legal['all-in'];
                // Keep room for calls and re-raises instead of always shoving.
                $behind = $maximum - $call;
                if ($behind <= 1 || ($equity > 0.94 && $random->getInt(0, 2) === 0)) {
                    return ['action' => 'all-in'];
                }
                if ($raise >= $maximum) {
                    if (! $bluff && ($call >= $behind || $random->getInt(1, 100) <= 35)) {
                        return ['action' => 'all-in'];
                    }
                    $raise = $call + (int) floor($behind * $random->getInt(30, 65) / 100);
                }

                return ['action' => 'raise', 'amount' => max($this->legal['raise'], $raise)];
            }
        }

        return ['action' => isset($this->legal['check']) ? 'check' : 'call'];
    }

    /** Expected fraction of the reachable pot, conditional on public betting. */
    private function equity(Randomizer $random): float
    {
        $rank = Cards::rank($this->cards);
        // Estimate pressure solely from the public price and reachable pot.
        $pressure = min(1.0, 3 * ($this->legal['call'] ?? 0) / $this->potAfterCall);
        $deck = array_values(array_diff(range(0, 51), $this->cards));
        $total = $lost = 0.0;
        if (count($this->opponents) === 1) {
            // Heads-up: all C(49, 3) possible holdings, without sampling noise.
            $opponent = $this->opponents[0];
            for ($i = 0; $i < 47; $i++) {
                for ($j = $i + 1; $j < 48; $j++) {
                    for ($k = $j + 1; $k < 49; $k++) {
                        $other = Cards::rank([$deck[$i], $deck[$j], $deck[$k]]);
                        $weight = self::weight($opponent['action'], $other, $pressure);
                        $total += $weight;
                        if ($other > $rank) {
                            $lost += $weight * $opponent['contest'];
                        }
                    }
                }
            }
        } else {
            for ($sample = 0; $sample < self::SAMPLES; $sample++) {
                $weight = 1.0;
                $atRisk = 0;
                $offset = 0;
                foreach ($this->opponents as $opponent) {
                    // A partial Fisher-Yates shuffle deals one hypothetical table
                    // without replacement. No real opponent cards are removed.
                    for ($i = $offset; $i < $offset + 3; $i++) {
                        $j = $random->getInt($i, 48);
                        [$deck[$i], $deck[$j]] = [$deck[$j], $deck[$i]];
                    }
                    $other = Cards::rank([$deck[$offset], $deck[$offset + 1], $deck[$offset + 2]]);
                    $offset += 3;
                    $weight *= self::weight($opponent['action'], $other, $pressure);
                    if ($other > $rank) {
                        // Side pots above a short stack remain winnable.
                        $atRisk = max($atRisk, $opponent['contest']);
                    }
                }
                $total += $weight;
                $lost += $weight * $atRisk;
            }
        }

        return 1 - $lost / ($total * $this->potAfterCall);
    }

    /**
     * A raise makes strong simulated holdings more likely, while leaving room
     * for bluffs. An all-in may simply be a short call.
     *
     * @param  array{int, int, int}  $rank
     */
    private static function weight(?string $action, array $rank, float $pressure): float
    {
        $strength = $rank[0] > 0 ? 1.0 : ($rank[1] / 10) ** 2;

        return match ($action) {
            'raise' => 0.28 + 2.4 * $strength + $pressure * 2 * $strength ** 2,
            'all-in' => 0.48 + 1.8 * $strength + $pressure * 1.5 * $strength ** 2,
            'call' => 0.72 + $strength,
            'check' => 1.15 - 0.55 * $strength,
            default => 1.0,
        };
    }
}

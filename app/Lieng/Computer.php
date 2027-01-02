<?php

namespace App\Lieng;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * One decision, with no reference to the deal, the other seats or any wallet.
 * "contest" is the part of the pot an opponent can win at the call price.
 *
 * @phpstan-type Opponent array{action: ?string, contest: int, shoveRate?: float, pending?: int}
 */
final readonly class Computer
{
    // Neutral prior. With a quarter of the weight on each new hand, a
    // single shove from this starting point only moves the rate to one half.
    public const INITIAL_SHOVE_RATE = 1 / 3;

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
        [$equity, $expectedReturn] = $this->estimate($random);
        $call = $this->legal['call'] ?? 0;
        $cost = $call / $this->potAfterCall;
        $field = count($this->opponents) + 1;
        $variation = $random->getInt(-20, 20) / 1000;

        // Recent losses must not turn a profitable call into a fold.
        if ($call > 0 && $expectedReturn < $call) {
            return ['action' => 'fold'];
        }

        if (isset($this->legal['raise'], $this->legal['all-in'])) {
            $value = $equity + $variation >= max(0.38, 1.35 / $field, $cost + 0.15);
            $actions = array_column($this->opponents, 'action');
            $unopened = $call === 0 && ! array_intersect(['all-in', 'ante', 'raise', 'call'], $actions);
            $checks = count(array_filter($actions, static fn ($move) => $move === 'check'));
            // Trap only if a player still has an opportunity to bet behind us.
            if ($unopened && $equity > 0.82 && in_array(null, $actions, true)
                && $random->getInt(1, 100) <= 26 - 14 * $aggression) {
                return ['action' => 'check'];
            }
            // Attack a checked pot more often in late position. Use the same
            // sizing for a steal and a thin value bet to avoid a fixed tell.
            $late = $checks === count($actions);
            $frequency = 5 + 10 * $aggression + 5 * $checks + ($late ? 4 : -4) * $focus;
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

    /**
     * @return array{float,float} Share of the current pot and expected chips back
     *                            after accounting for players who have yet to respond.
     */
    private function estimate(Randomizer $random): array
    {
        $rank = Cards::rank($this->cards);
        // Estimate pressure solely from the public price and reachable pot.
        $pressure = min(1.0, 3 * ($this->legal['call'] ?? 0) / $this->potAfterCall);
        $deck = array_values(array_diff(range(0, 51), $this->cards));
        $total = $lost = $extra = 0.0;
        // Price each hand category once, outside the simulation loop.
        $weights = $calls = [];
        foreach ($this->opponents as $index => $opponent) {
            for ($points = 0; $points <= 10; $points++) {
                $weights[$index][$points] = self::weight($opponent, $points, $pressure);
                if (isset($opponent['pending'])) {
                    $price = $opponent['pending'] / ($this->potAfterCall + $opponent['pending']);
                    $calls[$index][$points] = self::callChance($points, $price, count($this->opponents));
                }
            }
        }
        if (count($this->opponents) === 1) {
            // Heads-up: all C(49, 3) possible holdings, without sampling noise.
            $opponent = $this->opponents[0];
            for ($i = 0; $i < 47; $i++) {
                for ($j = $i + 1; $j < 48; $j++) {
                    for ($k = $j + 1; $k < 49; $k++) {
                        $other = Cards::rank([$deck[$i], $deck[$j], $deck[$k]]);
                        $weight = $weights[0][$other[0] > 0 ? 10 : $other[1]];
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
                $survive = 1.0;
                $incoming = 0.0;
                $offset = 0;
                foreach ($this->opponents as $index => $opponent) {
                    // A partial Fisher-Yates shuffle deals one hypothetical table
                    // without replacement. No real opponent cards are removed.
                    for ($i = $offset; $i < $offset + 3; $i++) {
                        $j = $random->getInt($i, 48);
                        [$deck[$i], $deck[$j]] = [$deck[$j], $deck[$i]];
                    }
                    $other = Cards::rank([$deck[$offset], $deck[$offset + 1], $deck[$offset + 2]]);
                    $offset += 3;
                    $points = $other[0] > 0 ? 10 : $other[1];
                    $weight *= $weights[$index][$points];
                    if (isset($opponent['pending'])) {
                        // Integrate both responses to the price. Only a weaker
                        // caller adds chips we can win. No private stacks used.
                        $chance = $calls[$index][$points];
                        if ($other > $rank) {
                            $survive *= 1 - $chance;
                        } else {
                            $incoming += $chance * $opponent['pending'];
                        }
                    } elseif ($other > $rank) {
                        // Side pots above a short stack remain winnable.
                        $atRisk = max($atRisk, $opponent['contest']);
                    }
                }
                $total += $weight;
                $lost += $weight * ($this->potAfterCall * (1 - $survive) + $survive * $atRisk);
                // If we lose to a short stack, count only the side pots
                // already funded rather than speculative further contributions.
                if ($atRisk === 0) {
                    $extra += $weight * $survive * $incoming;
                }
            }
        }

        $expected = $this->potAfterCall - $lost / $total;

        return [$expected / $this->potAfterCall, $expected + $extra / $total];
    }

    private static function callChance(int $points, float $price, int $opponents): float
    {
        // Approximate the percentile of a simulated point hand, allowing for
        // stronger combinations. Smooth the decision near the break-even price.
        $percentile = $points === 10 ? 1.0 : ($points + 0.5) * 0.096;
        $chance = $percentile ** min(4, $opponents);

        return max(0.0, min(1.0, 0.5 + 4 * ($chance - $price)));
    }

    /**
     * A raise makes strong simulated holdings more likely, while leaving room
     * for bluffs. After repeated shoves, the bet becomes less informative
     * until all hypothetical hands are equally likely again.
     *
     * @param  Opponent  $opponent
     */
    private static function weight(array $opponent, int $points, float $pressure): float
    {
        $strength = ($points / 10) ** 2;

        if ($opponent['action'] === 'all-in') {
            $rate = $opponent['shoveRate'] ?? self::INITIAL_SHOVE_RATE;
            $normal = 0.54 + 1.6 * $strength + $pressure * 1.5 * $strength ** 2;
            if ($rate < self::INITIAL_SHOVE_RATE) {
                // A usually quiet seat is more likely to be betting for value.
                // Leave some weight on weak hands even for a very rare shove.
                $selective = 0.12 + 4 * $strength ** 3;

                return $selective + ($normal - $selective) * $rate / self::INITIAL_SHOVE_RATE;
            }

            $frequent = min(1.0, max(0.0, ($rate - 0.5) / 0.4));

            return $normal + $frequent * (1 - $normal);
        }

        return match ($opponent['action']) {
            'raise' => 0.28 + 2.4 * $strength + $pressure * 2 * $strength ** 2,
            'call' => 0.72 + $strength + $pressure * (3 * $strength ** 2 - 0.4),
            'check' => 1.15 - 0.55 * $strength,
            default => 1.0,
        };
    }
}

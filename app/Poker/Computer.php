<?php

namespace App\Poker;

final readonly class Computer
{
    /**
     * @param  array{int,int}  $cards
     * @param  list<int>  $board
     * @param  array<string,int>  $actions
     */
    public function __construct(
        private array $cards,
        private array $board,
        private array $actions,
        private int $opponents,
        private int $reachable,
        private float $pressure,
        private int $pending,
    ) {}

    // Simulate from the 52-card universe minus what this seat can actually see.
    // Neither the dealer's draw pile nor folded hands are available here.
    private function equity(int $samples): float
    {
        $deck = array_values(array_diff(range(0, 51), $this->cards, $this->board));
        $missing = 5 - count($this->board);
        // Seats still facing a large raise will not all call. Sample their
        // participation using only the price relative to the contestable pot.
        $price = ($this->actions['call'] ?? 0) / max(1, $this->reachable);
        $callRate = (int) (1000 * max(.18, 1 - 1.85 * $price));
        $last = count($deck) - 1;
        $share = 0.0;
        $losses = 0;
        for ($i = 0; $i < $samples; $i++) {
            $players = $this->opponents - $this->pending;
            for ($j = 0; $j < $this->pending; $j++) {
                $players += (int) (mt_rand(0, 999) < $callRate);
            }
            $draws = $missing + 2 * max(1, $players);
            for ($j = 0; $j < $draws; $j++) {
                $k = mt_rand($j, $last);
                [$deck[$j], $deck[$k]] = [$deck[$k], $deck[$j]];
            }
            $board = [...$this->board, ...array_slice($deck, 0, $missing)];
            $mine = Cards::rank([...$this->cards, ...$board]);
            $ties = 1;
            for ($j = $missing; $j < $draws; $j += 2) {
                $other = Cards::rank([$deck[$j], $deck[$j + 1], ...$board]);
                if ($other > $mine) {
                    $losses++;

                    continue 2;
                }
                if ($other === $mine) {
                    $ties++;
                }
            }
            $share += 1 / $ties;
        }

        $equity = $share / $samples;

        // Adjust for likely stronger ranges without discounting a forced split.
        return $equity * (1 - .65 * $this->pressure * $losses / $samples);
    }

    /** @return array{action:string,amount?:int} */
    public function choose(float $focus = 0, float $aggression = .5): array
    {
        $call = $this->actions['call'] ?? 0;
        $pot = max(1, $this->reachable);
        $chance = $this->equity(280 + (int) ($focus * 220));
        $roll = random_int(0, 9999) / 10000;
        $edge = $chance - $call / $pot;
        $value = $chance > max(.32, 1.4 / (1 + $this->opponents));
        $bluff = $this->opponents <= 2 && $this->pressure < .5 && $call < .32 * $pot && $roll < .035 + .055 * $aggression;
        if (isset($this->actions['raise']) && ($bluff || ($value && $edge > .06 && $roll < .53 + .29 * $aggression))) {
            $target = $call + (int) round($pot * random_int(42, 87) / 100);

            return ['action' => 'raise', 'amount' => min($this->actions['all-in'], max($this->actions['raise'], $target))];
        }
        if ($call === 0) {
            return ['action' => 'check'];
        }
        if ($edge >= -.01 || ($edge > -.06 && $roll < .22 * $aggression)) {
            return ['action' => 'call', 'amount' => $call];
        }

        return ['action' => 'fold'];
    }
}

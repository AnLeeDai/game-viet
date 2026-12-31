<?php

namespace App\Lieng;

final class Computer
{
    /**
     * Estimate equity from the bot's own rank and the public betting state.
     *
     * @param  array{int, int, int}  $rank
     * @param  array<string, int>  $legal
     * @return array{action: string, amount?: int}
     */
    public static function choose(array $rank, array $legal, int $players, int $pot): array
    {
        $unknown = range(0, 51);
        unset($unknown[$rank[2]]);
        $unknown = array_values($unknown);
        $wins = 0;
        for ($i = 0; $i < 128; $i++) {
            shuffle($unknown);
            for ($opponent = 0; $opponent < $players - 1; $opponent++) {
                $offset = $opponent * 3;
                if (Cards::rank([$unknown[$offset], $unknown[$offset + 1], $unknown[$offset + 2]]) > $rank) {
                    continue 2;
                }
            }
            $wins++;
        }
        $equity = $wins / 128;
        $call = $legal['call'] ?? 0;
        $variation = random_int(-10, 10) / 100;
        if (isset($legal['raise'])
            && ($equity + $variation > max(0.29, 1.65 / $players) || ($call === 0 && random_int(1, 100) <= 6))) {
            $max = $legal['all-in'];
            if ($equity + $variation > 0.91 && random_int(1, 100) <= 40) {
                return ['action' => 'all-in'];
            }

            $raise = (int) round($call + $pot * max(0.08, $equity - 0.25) * random_int(30, 75) / 100);

            return ['action' => 'raise', 'amount' => min($max, max($legal['raise'], $raise))];
        }
        if ($call === 0) {
            return ['action' => 'check'];
        }

        return ['action' => $equity + $variation >= $call / ($pot + $call) + 0.045 ? 'call' : 'fold'];
    }
}

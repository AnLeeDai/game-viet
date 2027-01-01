<?php

namespace App\Phom;

/**
 * @phpstan-import-type State from Hand
 *
 * @phpstan-type Payment array{from:int,to:int,amount:int,reason:string,due?:int}
 * @phpstan-type Totals array{refunds:list<int>,debits:list<int>,awards:list<int>,sources:array<int,array<int,int>>,payments:list<Payment>}
 */
final class Settlement
{
    /**
     * Captures are append-only. Final results extend the same sequence so that
     * an already transferred last discard never has to be debited again.
     *
     * @param  State  $state
     * @return list<Payment>
     */
    public static function charges(array $state): array
    {
        $unit = max(1, $state['stake']);
        $charges = [];
        $winner = $state['winner'];
        $liable = $state['liable'];
        $live = isset($state['posted']);
        $included = 0;
        foreach ($state['captures'] as $capture) {
            if (! $capture['last'] || (! $live && ($winner === null || $capture['from'] === $liable))) {
                continue;
            }
            if ($capture['from'] === $liable) {
                $included += $state['posted'][count($charges)]['amount'] ?? $unit;
            }
            $charges[] = ['from' => $capture['from'], 'to' => $capture['to'], 'amount' => $unit, 'reason' => 'Ăn chốt'];
        }
        if ($winner === null) {
            return $charges;
        }
        if ($liable !== null) {
            $charges[] = ['from' => $liable, 'to' => $winner, 'amount' => 5 * (count($state['seats']) - 1) * $unit - $included, 'reason' => 'Đền ù'];

            return $charges;
        }
        foreach ($state['seats'] as $i => $seat) {
            if ($i === $winner) {
                continue;
            }
            if ($state['u']) {
                [$units, $reason] = [5, 'Ù'];
            } elseif ($seat['folded'] || empty($seat['layout']['melds'])) {
                [$units, $reason] = [4, $seat['folded'] ? 'Bỏ ván' : 'Móm'];
            } else {
                $place = $seat['place'] ?? throw new \LogicException('Missing place');
                [$units, $reason] = [$place - 1, 'Hạng '.$place];
            }
            $charges[] = ['from' => $i, 'to' => $winner, 'amount' => $units * $unit, 'reason' => $reason];
        }

        return $charges;
    }

    /**
     * @param  State  $state
     * @return Totals
     */
    public static function calculate(array $state): array
    {
        $debits = $awards = array_fill(0, count($state['seats']), 0);
        // Hands started on the old release still have a deposit to return.
        $refunds = isset($state['posted']) ? $debits : array_column($state['seats'], 'paid');
        $payments = self::charges($state);
        $sources = [];
        foreach ($payments as $index => $charge) {
            $payments[$index] = $state['posted'][$index] ?? $charge;
            ['from' => $from, 'to' => $to, 'amount' => $amount] = $payments[$index];
            if (! isset($debits[$from], $awards[$to]) || $from === $to || $amount < 0 || $amount > $charge['amount']) {
                throw new \LogicException('Invalid Phỏm payment');
            }
            if (! isset($state['posted'])) {
                $refunds[$from] -= $amount;
                if ($refunds[$from] < 0) {
                    throw new \LogicException('Invalid Phỏm deposit');
                }
            }
            $debits[$from] += $amount;
            $awards[$to] += $amount;
            $sources[$to][$from] = ($sources[$to][$from] ?? 0) + $amount;
        }

        return ['refunds' => array_values($refunds), 'debits' => $debits, 'awards' => $awards, 'sources' => $sources, 'payments' => $payments];
    }
}

<?php

namespace App\Phom;

/**
 * @phpstan-import-type State from Hand
 *
 * @phpstan-type Payment array{from:int,to:int,amount:int,reason:string}
 * @phpstan-type Totals array{refunds:list<int>,awards:list<int>,sources:array<int,array<int,int>>,payments:list<Payment>}
 */
final class Settlement
{
    public const RESERVE = 15;

    /**
     * A seat pays at most one last-discard penalty. Compensation replaces
     * the regular payouts and includes any chốt due from that same payer.
     *
     * @param  State  $state
     * @return Totals
     */
    public static function calculate(array $state): array
    {
        $winner = $state['winner'];
        $seats = $state['seats'];
        $refunds = array_column($seats, 'paid');
        $awards = array_fill(0, count($seats), 0);
        $payments = $sources = [];
        if ($winner !== null) {
            $pay = static function (int $from, int $to, int $units, string $reason) use (&$refunds, &$awards, &$payments, &$sources, $state): void {
                $amount = $units * max(1, $state['stake']);
                if ($amount > $refunds[$from] || $from === $to) {
                    throw new \LogicException('Invalid Phỏm payment');
                }
                $refunds[$from] -= $amount;
                $awards[$to] += $amount;
                $sources[$to][$from] = ($sources[$to][$from] ?? 0) + $amount;
                $payments[] = compact('from', 'to', 'amount', 'reason');
            };
            $liable = $state['liable'];
            if ($liable !== null) {
                $pay($liable, $winner, 5 * (count($seats) - 1), 'Đền ù');
            } else {
                foreach ($seats as $i => $seat) {
                    if ($i === $winner) {
                        continue;
                    }
                    if ($state['u']) {
                        $pay($i, $winner, 5, 'Ù');
                    } elseif ($seat['folded'] || empty($seat['layout']['melds'])) {
                        $pay($i, $winner, 4, $seat['folded'] ? 'Bỏ ván' : 'Móm');
                    } else {
                        $place = $seat['place'] ?? throw new \LogicException('Missing place');
                        $pay($i, $winner, $place - 1, 'Hạng '.$place);
                    }
                }
            }
            foreach ($state['captures'] as $capture) {
                if ($capture['last'] && $capture['from'] !== $liable) {
                    $pay($capture['from'], $capture['to'], 1, 'Ăn chốt');
                }
            }
        }

        $awards = array_values($awards);

        return compact('refunds', 'awards', 'sources', 'payments');
    }
}

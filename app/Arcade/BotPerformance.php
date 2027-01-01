<?php

namespace App\Arcade;

use Illuminate\Support\Facades\DB;

/**
 * Only settled outcomes cross this boundary. No hands, positions or player IDs.
 *
 * @phpstan-type Summary array{wins:int,draws:int,losses:int,lossRate:?float,level:string,focus:float}
 */
final class BotPerformance
{
    /** @param array<string, int> $outcomes Positive, negative or zero net result by seat. */
    public static function record(array $outcomes, int $seats): void
    {
        if ($outcomes === []) {
            return;
        }
        ksort($outcomes);
        $values = [];
        $bindings = [];
        foreach ($outcomes as $id => $net) {
            $expected = 1 / $seats;
            $values[] = '(?, ?, ?, ?, ?, ?)';
            array_push($bindings, $id, (int) ($net > 0), (int) ($net === 0), (int) ($net < 0),
                $expected, ($net > 0 ? 1 : ($net === 0 ? $expected : 0)) - $expected);
        }
        DB::statement('INSERT INTO bot_performances AS b (bot_id,wins,draws,losses,expected,form) VALUES '.implode(',', $values).'
            ON CONFLICT (bot_id) DO UPDATE SET
            wins = b.wins + excluded.wins, draws = b.draws + excluded.draws, losses = b.losses + excluded.losses,
            expected = b.expected + excluded.expected, form = 0.85 * b.form + 0.15 * excluded.form', $bindings);
    }

    /** @return Summary */
    public static function summary(?object $row): array
    {
        $wins = (int) ($row->wins ?? 0);
        $draws = (int) ($row->draws ?? 0);
        $losses = (int) ($row->losses ?? 0);
        $games = $wins + $draws + $losses;
        // A six-seat table has a different baseline from a duel. Shrink small samples.
        $baseline = ($row->expected ?? 0) / max(1, $games);
        $edge = ($wins - ($games - $draws) * $baseline) / ($games + 10);
        $recent = ($row->form ?? 0) * min(1, $games / 10);
        $focus = min(1.0, max(0.0, -2 * ($recent + $edge)));

        return [
            'wins' => $wins, 'draws' => $draws, 'losses' => $losses,
            'lossRate' => $games ? round(100 * $losses / $games, 1) : null,
            'level' => match (true) {
                $games < 10 => 'Đang đánh giá',
                $edge >= 0.1 => 'Cao thủ',
                $edge >= 0.03 => 'Giỏi',
                $edge >= -0.04 => 'Ổn định',
                default => 'Cần cải thiện',
            },
            'focus' => round($focus, 2),
        ];
    }

    public static function focus(string $id): float
    {
        return self::summary(DB::table('bot_performances')->where('bot_id', $id)->first())['focus'];
    }
}

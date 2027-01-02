<?php

namespace App\Pool;

use App\Arcade\BotPerformance;
use App\Arcade\GameBots;

/**
 * @phpstan-import-type Ball from PoolPhysics
 * @phpstan-import-type Frame from PoolPhysics
 * @phpstan-import-type Result from PoolPhysics
 * @phpstan-import-type Table from PoolMatch
 *
 * @phpstan-type Point array{float, float}
 * @phpstan-type Plan array{angle: float, power: float, x: float, y: float, merit: float, kind: string}
 */
final class PoolComputer
{
    /** Cushion lines used by PoolPhysics for a ball's centre. */
    private const CUSHIONS = [[0, 11], [0, 989], [1, 11], [1, 489]];

    /** @return array{angle: float, power: float, x: float, y: float} */
    public static function choose(PoolMatch $match): array
    {
        $focus = BotPerformance::focus(GameBots::opponent('pool', $match->id, $match->botId)['id']);

        return self::planShot($match->table(), $focus);
    }

    /**
     * @param  Table  $state
     * @return array{angle: float, power: float, x: float, y: float}
     */
    private static function planShot(array $state, float $focus): array
    {
        $balls = $state['balls'];
        $targets = $state['targets'];
        $cue = self::cue($balls);
        $start = hrtime(true);

        if ($state['breaking']) {
            $plans = self::breakPlans($balls, $cue);
        } else {
            $plans = self::prioritize([
                ...self::tablePlans($balls, $cue, $targets),
                ...($state['ballInHand'] ? self::placementPlans($balls, $targets) : []),
            ]);
        }

        if ($plans === []) {
            // With both direct and single-cushion routes blocked, probe escapes.
            foreach (range(-180, 170, 10) as $angle) {
                $plans[] = self::plan($cue, $angle, 70, 0, 'kick');
            }
        }
        $options = [];
        $bestScore = -INF;
        foreach ($plans as $plan) {
            // Keep searching difficult layouts if we have no clean pot yet.
            // A legal winning eight needs no further trial shots.
            $limit = $bestScore >= 80 ? 650_000_000 : 1_250_000_000;
            if ($bestScore === 1000.0 || ($options !== [] && hrtime(true) - $start >= $limit)) {
                break;
            }

            $position = $state['ballInHand'] ? [...$balls, [0, $plan['x'], $plan['y']]] : $balls;
            $result = PoolPhysics::strike($position, $plan['angle'], $plan['power'], record: false);
            $score = self::evaluate($state, $result, $focus);
            $bestScore = max($bestScore, $score);
            $options[] = [
                'plan' => $plan,
                'score' => $score,
            ];
        }

        usort($options, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $best = $options[0];

        $equivalent = [$best['plan'], $best['plan']];
        $tolerance = (1 - $focus) * ($state['breaking'] ? 2.0 : 0.25);
        if ($best['score'] >= 0) {
            foreach (array_slice($options, 1, 6) as $option) {
                if ($tolerance >= $best['score'] - $option['score']) {
                    $equivalent[] = $option['plan'];
                }
            }
        }
        $shot = $equivalent[array_rand($equivalent)];

        return ['angle' => $shot['angle'], 'power' => $shot['power'], 'x' => $shot['x'], 'y' => $shot['y']];
    }

    /**
     * @param  Frame  $balls
     * @param  Ball  $cue
     * @return list<Plan>
     */
    private static function breakPlans(array $balls, array $cue): array
    {
        [, $x, $y] = $cue;
        $head = array_reduce($balls, static function (?array $lead, array $ball): ?array {
            return $ball[0] !== 0 && ($lead === null || $ball[1] < $lead[1]) ? $ball : $lead;
        });
        $aim = $head === null ? 0.0 : self::angle($head[1] - $x, $head[2] - $y);
        $plans = [];
        foreach ([100, 95, 91] as $power) {
            foreach ([0, -0.3, 0.15, -1.45, 0.6, 1.4] as $offset) {
                $plans[] = self::plan($cue, $aim + $offset, $power, 0, 'break');
            }
        }

        return $plans;
    }

    /**
     * @param  Frame  $balls
     * @param  Ball  $cue
     * @param  list<int>  $targets
     * @return list<Plan>
     */
    private static function tablePlans(array $balls, array $cue, array $targets): array
    {
        [, $x, $y] = $cue;
        $plans = [];
        foreach ($balls as $ball) {
            [$number, $bx, $by] = $ball;
            if (! in_array($number, $targets, true)) {
                continue;
            }

            $distance = hypot($bx - $x, $by - $y);
            if (self::clearPath($balls, $number, $x, $y, $bx, $by)) {
                foreach ([0.0, -1.0, 1.0] as $nudge) {
                    $plans[] = self::plan(
                        $cue, self::angle($bx - $x, $by - $y) + $nudge,
                        26 + $distance / 18, 75 - $distance / 15 - abs($nudge), 'safety',
                    );
                }
            } else {
                foreach (self::CUSHIONS as [$axis, $edge]) {
                    $bounce = self::bounce([$x, $y], [$bx, $by], $axis, $edge);
                    if ($bounce !== null
                        && self::clearPath($balls, $number, $x, $y, $bounce[0], $bounce[1])
                        && self::clearPath($balls, $number, $bounce[0], $bounce[1], $bx, $by)) {
                        $travel = hypot($x - $bounce[0], $y - $bounce[1]) + hypot($bx - $bounce[0], $by - $bounce[1]);
                        $plans[] = self::plan($cue, self::angle($bounce[0] - $x, $bounce[1] - $y), 43 + $travel / 19, 62 - $travel / 30, 'kick');
                    }
                }
            }

            foreach (PoolPhysics::POCKETS as $pocket) {
                $pot = self::pot($balls, $cue, $ball, $pocket);
                if ($pot !== null) {
                    $plans[] = $pot;
                }
                foreach (self::CUSHIONS as [$axis, $edge]) {
                    $bounce = self::bounce([$bx, $by], $pocket, $axis, $edge);
                    if ($bounce === null || ! self::clearPath($balls, $number, $bounce[0], $bounce[1], $pocket[0], $pocket[1])) {
                        continue;
                    }
                    $bank = self::pot($balls, $cue, $ball, $bounce, hypot($pocket[0] - $bounce[0], $pocket[1] - $bounce[1]));
                    if ($bank !== null) {
                        $plans[] = $bank;
                    }
                }
            }
        }

        return $plans;
    }

    /**
     * @param  Frame  $balls
     * @param  list<int>  $targets
     * @return list<Plan>
     */
    private static function placementPlans(array $balls, array $targets): array
    {
        $plans = [];
        foreach ($balls as $ball) {
            [$number, $bx, $by] = $ball;
            if (! in_array($number, $targets, true)) {
                continue;
            }
            foreach (PoolPhysics::POCKETS as [$px, $py]) {
                $distance = hypot($px - $bx, $py - $by);
                if ($distance < 1 || ! self::clearPath($balls, $number, $bx, $by, $px, $py)) {
                    continue;
                }
                foreach ([72, 130] as $offset) {
                    $x = round($bx - ($px - $bx) * $offset / $distance);
                    $y = round($by - ($py - $by) * $offset / $distance);
                    if (PoolPhysics::canPlace($balls, $x, $y)) {
                        $pot = self::pot($balls, [0, $x, $y], $ball, [$px, $py]);
                        if ($pot !== null) {
                            $plans[] = $pot;
                        }
                    }
                }
            }
        }

        return $plans;
    }

    /**
     * @param  Frame  $balls
     * @param  Ball  $cue
     * @param  Ball  $ball
     * @param  Point  $destination
     * @return ?Plan
     */
    private static function pot(array $balls, array $cue, array $ball, array $destination, float $bankTravel = 0): ?array
    {
        [, $x, $y] = $cue;
        [$number, $bx, $by] = $ball;
        [$tx, $ty] = $destination;
        $travel = hypot($tx - $bx, $ty - $by);
        if ($travel < 1 || ! self::clearPath($balls, $number, $bx, $by, $tx, $ty)) {
            return null;
        }

        $normalX = ($tx - $bx) / $travel;
        $normalY = ($ty - $by) / $travel;
        $gx = $bx - 2 * PoolPhysics::RADIUS * $normalX;
        $gy = $by - 2 * PoolPhysics::RADIUS * $normalY;
        $approach = hypot($gx - $x, $gy - $y);
        $alignment = (($gx - $x) * $normalX + ($gy - $y) * $normalY) / max(1.0, $approach);
        if ($alignment < 0.26 || $gx < 11 || $gx > 989 || $gy < 11 || $gy > 489
            || ! self::clearPath($balls, $number, $x, $y, $gx, $gy)) {
            return null;
        }

        $effective = $approach + ($travel + 1.25 * $bankTravel) / $alignment;

        return self::plan(
            $cue, self::angle($gx - $x, $gy - $y), 19 + $effective / 17,
            310 + 95 * $alignment - $effective * 0.28 - ($bankTravel > 0 ? 95 : 0),
            $bankTravel > 0 ? 'bank' : 'pot',
        );
    }

    /**
     * @param  Point  $from
     * @param  Point  $to
     * @param  0|1  $axis
     * @return ?Point
     */
    private static function bounce(array $from, array $to, int $axis, int $edge): ?array
    {
        $denominator = 2 * $edge - $to[$axis] - $from[$axis];
        if (abs($denominator) < 0.001) {
            return null;
        }
        $fraction = ($edge - $from[$axis]) / $denominator;
        $other = 1 - $axis;
        $along = $from[$other] + ($to[$other] - $from[$other]) * $fraction;
        $length = $axis === 0 ? PoolPhysics::HEIGHT : PoolPhysics::WIDTH;
        if ($fraction <= 0 || $fraction >= 1 || $along < 28 || $along > $length - 28
            || ($axis === 1 && abs($along - PoolPhysics::WIDTH / 2) < 28)) {
            return null;
        }

        return $axis === 0 ? [(float) $edge, $along] : [$along, (float) $edge];
    }

    /**
     * @param  list<Plan>  $plans
     * @return list<Plan>
     */
    private static function prioritize(array $plans): array
    {
        usort($plans, static fn (array $a, array $b): int => $b['merit'] <=> $a['merit']);
        $categories = ['pot' => 12, 'bank' => 5, 'safety' => 5, 'kick' => 5];
        $selected = [];
        foreach ($plans as $plan) {
            if ($categories[$plan['kind']] > 0) {
                $selected[] = $plan;
                $categories[$plan['kind']]--;
            }
        }

        // Test at least one of each available tactic before refining the best lines.
        $diverse = [];
        foreach ($selected as $plan) {
            $diverse[$plan['kind']] ??= $plan;
        }
        $variants = [];
        foreach (array_slice($selected, 0, 9) as $plan) {
            foreach ([[0.0, -13], [0.0, 18], [-0.35, 0], [0.35, 6]] as [$angle, $power]) {
                $variants[] = self::plan([0, $plan['x'], $plan['y']], $plan['angle'] + $angle, $plan['power'] + $power, $plan['merit'], $plan['kind']);
            }
        }

        $unique = [];
        foreach ([...array_values($diverse), ...array_slice($selected, 0, 9), ...$variants, ...array_slice($selected, 9)] as $plan) {
            $key = "{$plan['x']},{$plan['y']}:{$plan['angle']}:{$plan['power']}";
            $unique[$key] ??= $plan;
        }

        return array_values($unique);
    }

    /**
     * @param  Table  $state
     * @param  Result  $result
     */
    private static function evaluate(array $state, array $result, float $focus): float
    {
        $targets = $state['targets'];
        $breaking = $state['breaking'];
        $foul = PoolMatch::shotFoul($result, $targets, $breaking);
        $potted = $result['pocketed'];
        $objects = array_values(array_diff($potted, [0, 8]));
        // On an open table it is the first potted ball that assigns groups.
        $own = array_values(array_intersect($objects, $targets));
        if (! $breaking && in_array(8, $potted, true)) {
            return $targets === [8] && $foul === null ? 1000.0 : -1000.0;
        }
        if ($foul !== null) {
            return -90.0 - count($potted) - ($foul === 'scratch' ? 10 : 0);
        }

        $keepsTurn = $breaking ? $objects !== [] : $own !== [];
        $group = $keepsTurn ? $state['group'] : $state['otherGroup'];
        if ($keepsTurn && ! $breaking && $group === null && $own !== []) {
            $group = $own[0] < 8 ? 'solid' : 'stripe';
            $own = array_values(array_filter($own, static fn (int $number): bool => ($number < 8) === ($group === 'solid')));
        }

        $quality = self::nextOpportunity($result['balls'], $group);
        $count = $breaking ? count($objects) : count($own);
        $score = 22 + ($keepsTurn ? 45 + 20 * $count + (24 + 10 * $focus) * $quality : -(23 + 18 * $focus) * $quality);
        $score -= 5 * (count($objects) - $count);
        if (! $breaking && $group !== null) {
            $onEight = ! array_any($result['balls'], static fn (array $ball): bool => $ball[0] !== 0 && $ball[0] !== 8 && ($ball[0] < 8) === ($group === 'solid'));
            if ($onEight) {
                // Prefer position on the final eight. On defense, deny a direct finish.
                $score += ($keepsTurn ? 22 : -40) * $quality;
            }
        }
        if ($breaking) {
            $score += min(4, count($result['rails']) * 0.6);
        }

        return $score;
    }

    /** @param Frame $balls */
    private static function nextOpportunity(array $balls, ?string $group): float
    {
        $cue = array_find($balls, static fn (array $ball): bool => $ball[0] === 0);
        if ($cue === null) {
            return 0.0;
        }
        $targets = array_filter($balls, static fn (array $ball): bool => $ball[0] !== 0 && $ball[0] !== 8
            && ($group === null || ($ball[0] < 8) === ($group === 'solid')));
        if ($targets === []) {
            $targets = array_filter($balls, static fn (array $ball): bool => $ball[0] === 8);
        }
        $quality = 0.0;
        $visible = 0;
        $routes = 0;
        foreach ($targets as $target) {
            if (self::clearPath($balls, $target[0], $cue[1], $cue[2], $target[1], $target[2])) {
                $visible++;
            }
            foreach (PoolPhysics::POCKETS as $pocket) {
                $pot = self::pot($balls, $cue, $target, $pocket);
                if ($pot !== null) {
                    $routes++;
                    $quality = max($quality, min(1.0, $pot['merit'] / 400));
                }
            }
        }

        // Prefer a safety that hides the object balls to a miss leaving
        // a direct hit. When retaining the table, value multiple pot routes.
        if ($routes === 0) {
            return $visible === 0 ? 0.0 : 0.12;
        }

        return min(1.0, 0.14 + 0.78 * $quality + 0.04 * min(2, $routes - 1));
    }

    /**
     * @param  Frame  $balls
     * @return Ball
     */
    private static function cue(array $balls): array
    {
        $cue = array_find($balls, static fn (array $ball): bool => $ball[0] === 0);
        if ($cue !== null) {
            return $cue;
        }

        [$x, $y] = PoolPhysics::openSpot($balls, 385.0);

        return [0, $x, $y];
    }

    /**
     * @param  Ball  $cue
     * @return Plan
     */
    private static function plan(array $cue, float $angle, float $power, float $merit, string $kind): array
    {
        return [
            'angle' => round($angle, 1), 'power' => round(max(1.0, min(100.0, $power))),
            'x' => $cue[1], 'y' => $cue[2], 'merit' => $merit, 'kind' => $kind,
        ];
    }

    /** @param Frame $balls */
    private static function clearPath(array $balls, int $target, float $x, float $y, float $tx, float $ty): bool
    {
        $dx = $tx - $x;
        $dy = $ty - $y;
        $length = max(1, $dx ** 2 + $dy ** 2);
        foreach ($balls as [$number, $bx, $by]) {
            if ($number === 0 || $number === $target) {
                continue;
            }
            $progress = min(1, max(0, (($bx - $x) * $dx + ($by - $y) * $dy) / $length));
            if (($bx - $x - $progress * $dx) ** 2 + ($by - $y - $progress * $dy) ** 2 < (2 * PoolPhysics::RADIUS) ** 2) {
                return false;
            }
        }

        return true;
    }

    private static function angle(float $x, float $y): float
    {
        return rad2deg(atan2($y, $x));
    }
}

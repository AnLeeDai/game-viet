<?php

namespace App\Pool;

use Random\Randomizer;

/**
 * @phpstan-type Ball array{int, float, float}
 * @phpstan-type Frame list<Ball>
 * @phpstan-type SoundEvent array{int, 'cue'|'contact'|'cushion'|'pocket', float, float, float, int}
 * @phpstan-type Result array{balls: Frame, frames: list<Frame>, sounds: list<SoundEvent>, duration: int, pocketed: list<int>, first: ?int, rails: list<int>, railAfterContact: bool}
 */
final class PoolPhysics
{
    public const WIDTH = 1000;

    public const HEIGHT = 500;

    public const RADIUS = 11;

    public const FRAME_MS = 25;

    private const TICKS_PER_SECOND = 240;

    public const POCKETS = [[0, 0], [500, 0], [1000, 0], [0, 500], [500, 500], [1000, 500]];

    /** @return Frame */
    public static function rack(?Randomizer $random = null): array
    {
        $random ??= new Randomizer;
        $solid = $random->getInt(1, 7);
        $stripe = $random->getInt(9, 15);
        $corners = $random->shuffleArray([$solid, $stripe]);
        $numbers = $random->shuffleArray(array_values(array_diff(range(1, 15), [8, $solid, $stripe])));
        array_splice($numbers, 4, 0, [8]);
        array_splice($numbers, 10, 0, [$corners[0]]);
        $numbers[] = $corners[1];

        $balls = [[0, 235.0, 250.0]];
        $index = 0;
        for ($row = 0; $row < 5; $row++) {
            for ($column = 0; $column <= $row; $column++) {
                $balls[] = [
                    $numbers[$index++],
                    735 + $row * 19.35,
                    250 + ($column - $row / 2) * 22.34,
                ];
            }
        }

        return $balls;
    }

    /** @param Frame $balls */
    public static function canPlace(array $balls, float $x, float $y): bool
    {
        if ($x < self::RADIUS || $x > self::WIDTH - self::RADIUS
            || $y < self::RADIUS || $y > self::HEIGHT - self::RADIUS || self::inPocket($x, $y)) {
            return false;
        }
        foreach ($balls as [$number, $ballX, $ballY]) {
            if ($number !== 0 && hypot($x - $ballX, $y - $ballY) < 2 * self::RADIUS) {
                return false;
            }
        }

        return true;
    }

    /** @param Frame $balls
     * @return array{float, float}
     */
    public static function openSpot(array $balls, float $startX): array
    {
        for ($offset = 0; $offset <= 500; $offset += 12) {
            foreach ([250.0, 190.0, 310.0, 125.0, 375.0] as $y) {
                foreach ([$startX - $offset, $startX + $offset] as $x) {
                    if (self::canPlace($balls, $x, $y)) {
                        return [$x, $y];
                    }
                }
            }
        }

        throw new \LogicException('The table has no free spot.');
    }

    /** @param Frame $balls
     * @return Result
     */
    public static function strike(array $balls, float $angle, float $power, bool $record = true): array
    {
        $radians = deg2rad($angle);
        $speed = 40 + 23 * $power;
        $moving = [];
        foreach ($balls as [$number, $x, $y]) {
            $moving[$number] = [$x, $y, $number === 0 ? cos($radians) * $speed : 0.0, $number === 0 ? sin($radians) * $speed : 0.0];
        }
        $pocketed = [];
        $rails = [];
        $railAfterContact = false;
        $first = null;
        $frames = $record ? [self::positions($moving)] : [];
        $sounds = [];
        $contactTicks = [];
        $duration = 0;
        if ($record && isset($moving[0])) {
            $sounds[] = self::sound(0, 'cue', $moving[0][0], $moving[0][1], $power / 100, 0);
        }

        for ($tick = 1; $tick <= 2400; $tick++) {
            foreach ($moving as $number => [$x, $y, $vx, $vy]) {
                if ($vx === 0.0 && $vy === 0.0) {
                    continue;
                }
                $x += $vx / self::TICKS_PER_SECOND;
                $y += $vy / self::TICKS_PER_SECOND;
                if (self::inPocket($x, $y)) {
                    unset($moving[$number]);
                    $pocketed[] = $number;
                    if ($record) {
                        $sounds[] = self::sound($tick, 'pocket', $x, $y, 0.4 + hypot($vx, $vy) / 2300, $number);
                    }

                    continue;
                }
                $horizontal = $x < self::RADIUS || $x > self::WIDTH - self::RADIUS;
                $vertical = $y < self::RADIUS || $y > self::HEIGHT - self::RADIUS;
                if ($horizontal || $vertical) {
                    if ($first !== null) {
                        $railAfterContact = true;
                        if ($number !== 0) {
                            $rails[$number] = $number;
                        }
                    }
                    $x = min(self::WIDTH - self::RADIUS, max(self::RADIUS, $x));
                    $y = min(self::HEIGHT - self::RADIUS, max(self::RADIUS, $y));
                    $impact = max($horizontal ? abs($vx) : 0, $vertical ? abs($vy) : 0);
                    if ($record && $impact > 18) {
                        $sounds[] = self::sound($tick, 'cushion', $x, $y, $impact / 1500, $number);
                    }
                    $vx *= $horizontal ? -0.82 : 1;
                    $vy *= $vertical ? -0.82 : 1;
                }
                $length = hypot($vx, $vy);
                $factor = $length > 4 ? max(0.0, 0.9985 - 0.61 / $length) : 0.0;
                $moving[$number] = [$x, $y, $vx * $factor, $vy * $factor];
            }

            $keys = array_keys($moving);
            $count = count($keys);
            for ($i = 0; $i < $count; $i++) {
                $a = $keys[$i];
                [$ax, $ay, $avx, $avy] = $moving[$a];
                for ($j = $i + 1; $j < $count; $j++) {
                    $b = $keys[$j];
                    // Most pairs are far apart. Leave velocities untouched until contact.
                    $dx = $moving[$b][0] - $ax;
                    if (abs($dx) >= 2 * self::RADIUS) {
                        continue;
                    }
                    $dy = $moving[$b][1] - $ay;
                    $distanceSquared = $dx * $dx + $dy * $dy;
                    if ($distanceSquared >= (2 * self::RADIUS) ** 2) {
                        continue;
                    }
                    [$bx, $by, $bvx, $bvy] = $moving[$b];
                    $distance = sqrt($distanceSquared);
                    $nx = $distance > 0.0001 ? $dx / $distance : 1.0;
                    $ny = $distance > 0.0001 ? $dy / $distance : 0.0;
                    $separation = (2 * self::RADIUS - $distance) * 0.5;
                    $approach = ($bvx - $avx) * $nx + ($bvy - $avy) * $ny;
                    if ($approach < 0 && $first === null && ($a === 0 || $b === 0)) {
                        $first = $a === 0 ? $b : $a;
                    }
                    $impulse = min(0.0, $approach) * 0.96;
                    if ($record && $impulse < -18) {
                        $pair = min($a, $b) * 16 + max($a, $b);
                        if ($tick - ($contactTicks[$pair] ?? -8) >= 8) {
                            $sounds[] = self::sound($tick, 'contact', ($ax + $bx) / 2, ($ay + $by) / 2, -$impulse / 1650, $a);
                            $contactTicks[$pair] = $tick;
                        }
                    }
                    $ax -= $nx * $separation;
                    $ay -= $ny * $separation;
                    $avx += $impulse * $nx;
                    $avy += $impulse * $ny;
                    $moving[$a] = [$ax, $ay, $avx, $avy];
                    $moving[$b] = [$bx + $nx * $separation, $by + $ny * $separation, $bvx - $impulse * $nx, $bvy - $impulse * $ny];
                }
            }
            $active = false;
            foreach ($moving as [, , $vx, $vy]) {
                if ($vx !== 0.0 || $vy !== 0.0) {
                    $active = true;
                    break;
                }
            }
            if ($record && ($tick % 6 === 0 || ! $active)) {
                $frames[] = self::positions($moving);
                $duration = self::time($tick);
            }
            if (! $active) {
                break;
            }
        }

        return [
            'balls' => self::positions($moving), 'frames' => $frames, 'sounds' => $sounds, 'duration' => $duration, 'pocketed' => $pocketed,
            'first' => $first, 'rails' => array_values($rails), 'railAfterContact' => $railAfterContact,
        ];
    }

    private static function time(int $tick): int
    {
        return (int) round($tick * 1000 / self::TICKS_PER_SECOND);
    }

    /**
     * @param  'cue'|'contact'|'cushion'|'pocket'  $type
     * @return SoundEvent
     */
    private static function sound(int $tick, string $type, float $x, float $y, float $force, int $number): array
    {
        return [self::time($tick), $type, round($x, 1), round($y, 1), round(min(1.0, $force), 3), $number];
    }

    private static function inPocket(float $x, float $y): bool
    {
        if ($y >= 25 && $y <= self::HEIGHT - 25) {
            return false;
        }
        foreach (self::POCKETS as [$px, $py]) {
            $radius = $px === 500 ? 25 : 24;
            if (($x - $px) ** 2 + ($y - $py) ** 2 < $radius ** 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array{float, float, float, float}>  $moving
     * @return Frame
     */
    private static function positions(array $moving): array
    {
        $positions = [];
        foreach ($moving as $number => [$x, $y]) {
            $positions[] = [$number, round($x, 2), round($y, 2)];
        }

        return $positions;
    }
}

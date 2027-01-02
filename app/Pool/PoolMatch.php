<?php

namespace App\Pool;

use App\Arcade\GameBots;

/**
 * @phpstan-import-type Frame from PoolPhysics
 * @phpstan-import-type Result from PoolPhysics
 * @phpstan-import-type SoundEvent from PoolPhysics
 *
 * @phpstan-type Shot array{angle: float, power: float, x?: ?float, y?: ?float}
 * @phpstan-type Table array{balls: Frame, breaking: bool, ballInHand: bool, targets: list<int>, group: ?string, otherGroup: ?string}
 * @phpstan-type Motion array{version: int, interval: int, frames: list<Frame>, sounds?: list<SoundEvent>, duration?: int}
 * @phpstan-type Turn array{seat: string, pocketed: list<int>, foul: ?string}
 * @phpstan-type StoredMatch array{id: string, botId?: ?string, mode: string, level?: string, playerColor: string, turn: string, balls: Frame, groups: array{w: ?string, b: ?string}, breaking: bool, ballInHand: bool, winner: ?string, reason: ?string, version: int, last: ?Turn, motion: ?Motion}
 */
final class PoolMatch
{
    /** @var StoredMatch */
    private array $state;

    public function __construct(public readonly string $id, string $mode, string $playerColor, public readonly ?string $botId = null)
    {
        $this->state = [
            'id' => $id, 'botId' => $botId, 'mode' => $mode, 'playerColor' => $playerColor,
            'turn' => 'w', 'balls' => PoolPhysics::rack(), 'groups' => ['w' => null, 'b' => null],
            'breaking' => true, 'ballInHand' => false, 'winner' => null, 'reason' => null,
            'version' => 0, 'last' => null, 'motion' => null,
        ];
    }

    /** @param StoredMatch $state */
    public static function restore(array $state): self
    {
        $match = new self($state['id'], $state['mode'], $state['playerColor'], botId: $state['botId'] ?? null);
        unset($state['level']);
        $match->state = $state;

        return $match;
    }

    /** @return StoredMatch */
    public function store(bool $keepMotion = false): array
    {
        return $keepMotion ? $this->state : ['motion' => null] + $this->state;
    }

    public function version(): int
    {
        return $this->state['version'];
    }

    public function ply(): int
    {
        return $this->version();
    }

    /** @return list<Motion> */
    public function framesAfter(int $version): array
    {
        $motion = $this->state['motion'];

        return $motion !== null && $motion['version'] > $version ? [$motion] : [];
    }

    public function statusAtCurrentPosition(): string
    {
        return $this->state['winner'] === null ? 'playing' : 'finished';
    }

    public function canShoot(?string $color): bool
    {
        return $this->state['winner'] === null
            && ($this->state['mode'] === 'local' || $this->state['turn'] === $color);
    }

    public function computerTurn(): bool
    {
        return $this->state['mode'] === 'computer' && $this->canShoot(self::other($this->state['playerColor']));
    }

    /** @return Table */
    public function table(): array
    {
        $seat = $this->state['turn'];

        return [
            'balls' => $this->state['balls'], 'breaking' => $this->state['breaking'],
            'ballInHand' => $this->state['ballInHand'], 'targets' => $this->targets(),
            'group' => $this->state['groups'][$seat], 'otherGroup' => $this->state['groups'][self::other($seat)],
        ];
    }

    /** @return array{id: string, mode: string, status: string, playerColor: string, winner: ?string, ...<string, mixed>} */
    public function snapshot(?string $color = null, bool $ready = true): array
    {
        $state = $this->state;
        unset($state['motion']);
        $color ??= $state['playerColor'];
        $cue = $state['ballInHand'] ? PoolPhysics::openSpot($state['balls'], 235.0) : null;

        return array_replace($state, [
            'playerColor' => $color,
            'bot' => $ready && $state['mode'] === 'computer' ? GameBots::opponent('pool', $this->id, $this->botId) : null,
            'status' => $this->statusAtCurrentPosition(),
            'canShoot' => $ready && $this->canShoot($color),
            'computerTurn' => $ready && $this->computerTurn(),
            'placement' => $cue,
        ]);
    }

    /** @param Shot $shot */
    public function shoot(array $shot): bool
    {
        $balls = $this->state['balls'];
        if ($this->state['ballInHand']) {
            if (! isset($shot['x'], $shot['y']) || ! PoolPhysics::canPlace($balls, $shot['x'], $shot['y'])) {
                return false;
            }
            $balls[] = [0, $shot['x'], $shot['y']];
        }

        $result = PoolPhysics::strike($balls, $shot['angle'], $shot['power']);
        $this->apply($result);

        return true;
    }

    /** @param Result $result */
    private function apply(array $result): void
    {
        $seat = $this->state['turn'];
        $opponent = self::other($seat);
        $breaking = $this->state['breaking'];
        $pocketed = $result['pocketed'];
        $balls = $result['balls'];
        $objects = array_values(array_diff($pocketed, [0, 8]));
        $eight = in_array(8, $pocketed, true);
        $targets = $this->targets();
        $foul = $this->foul($result);

        $this->state['last'] = ['seat' => $seat, 'pocketed' => $pocketed, 'foul' => $foul];
        $this->state['breaking'] = false;

        if ($eight && $breaking) {
            [$x, $y] = PoolPhysics::openSpot($balls, 735.0);
            $balls[] = [8, $x, $y];
        } elseif ($eight) {
            $won = $foul === null && $targets === [8];
            $this->state['winner'] = $won ? $seat : $opponent;
            $this->state['reason'] = $won ? 'eight' : 'earlyEight';
        }
        if ($foul !== null && $this->state['winner'] === null) {
            $balls = array_values(array_filter($balls, static fn (array $ball): bool => $ball[0] !== 0));
            $this->state['ballInHand'] = true;
            $this->state['turn'] = $opponent;
        } else {
            $this->state['ballInHand'] = false;
            if (! $breaking && $this->state['groups'][$seat] === null && $objects !== [] && $foul === null) {
                $group = self::group($objects[0]);
                $otherGroup = $group === 'solid' ? 'stripe' : 'solid';
                $this->state['groups'] = $seat === 'w'
                    ? ['w' => $group, 'b' => $otherGroup]
                    : ['w' => $otherGroup, 'b' => $group];
            }
            $own = array_intersect($objects, $targets);
            if ($this->state['winner'] === null && ($breaking ? $objects === [] : $own === [])) {
                $this->state['turn'] = $opponent;
            }
        }

        $this->state['balls'] = $balls;
        $this->state['version']++;
        $this->state['motion'] = [
            'version' => $this->version(), 'interval' => PoolPhysics::FRAME_MS, 'frames' => $result['frames'],
            'sounds' => $result['sounds'], 'duration' => $result['duration'],
        ];
    }

    /** @return list<int> */
    public function targets(): array
    {
        $group = $this->state['groups'][$this->state['turn']];
        $numbers = [];
        foreach ($this->state['balls'] as [$number]) {
            if ($number !== 0 && $number !== 8 && ($group === null || self::group($number) === $group)) {
                $numbers[] = $number;
            }
        }

        return $numbers === [] ? [8] : $numbers;
    }

    /** @param Result $result */
    public function foul(array $result): ?string
    {
        return self::shotFoul($result, $this->targets(), $this->state['breaking']);
    }

    /**
     * @param  Result  $result
     * @param  list<int>  $targets
     */
    public static function shotFoul(array $result, array $targets, bool $breaking): ?string
    {
        if (in_array(0, $result['pocketed'], true)) {
            return 'scratch';
        }
        if ($result['first'] === null) {
            return 'miss';
        }
        if (! $breaking && ! in_array($result['first'], $targets, true)) {
            return 'wrongBall';
        }
        if ($breaking && $result['pocketed'] === [] && count($result['rails']) < 4) {
            return 'weakBreak';
        }
        if ($result['pocketed'] === [] && ! $result['railAfterContact']) {
            return 'noRail';
        }

        return null;
    }

    public function resign(string $seat): void
    {
        $this->state['winner'] = self::other($seat);
        $this->state['reason'] = 'resigned';
        $this->state['version']++;
        $this->state['motion'] = null;
    }

    private static function group(int $number): string
    {
        return $number < 8 ? 'solid' : 'stripe';
    }

    private static function other(string $seat): string
    {
        return $seat === 'w' ? 'b' : 'w';
    }
}

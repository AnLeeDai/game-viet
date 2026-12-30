import type { Ball, Motion } from './types';

const radius = 11;

export type Orientation = readonly [number, number, number, number];
export const upright: Orientation = [0, 0, 0, 1];
export type BallPose = {
    ball: Ball;
    orientation: Orientation;
    drop?: number;
};

function orient(pose: Orientation, dx: number, dy: number): Orientation {
    const distance = Math.hypot(dx, dy);
    if (distance < 0.001) return pose;
    const halfAngle = distance / (2 * radius);
    const sin = Math.sin(halfAngle) / distance;
    const ax = -dy * sin;
    const ay = dx * sin;
    const aw = Math.cos(halfAngle);
    const [bx, by, bz, bw] = pose;

    return [
        aw * bx + ax * bw + ay * bz,
        aw * by - ax * bz + ay * bw,
        aw * bz + ax * by - ay * bx,
        aw * bw - ax * bx - ay * by,
    ];
}

export function bakeMotion(
    clip: Motion,
    previous: ReadonlyMap<number, Orientation>,
) {
    const duration = clip.duration ?? (clip.frames.length - 1) * clip.interval;
    const rolls = new Map(previous);
    const captured = new Map<number, Orientation>();
    const segments = clip.frames.slice(0, -1).map((frame, index) => {
        const next = new Map(
            clip.frames[index + 1].map((ball) => [ball[0], ball] as const),
        );
        const time = index * clip.interval;
        const segmentDuration = Math.min(clip.interval, duration - time);
        const paths = frame.map(([number, x, y]) => {
            const end = next.get(number);
            const orientation = rolls.get(number) ?? upright;
            const dx = (end?.[1] ?? x) - x;
            const dy = (end?.[2] ?? y) - y;
            if (end) rolls.set(number, orient(orientation, dx, dy));
            else {
                captured.set(number, orientation);
                rolls.delete(number);
            }

            return { number, x, y, dx, dy, orientation, moving: Boolean(end) };
        });

        return { time, segmentDuration, paths };
    });

    const pockets = (clip.sounds ?? [])
        .filter((sound) => sound[1] === 'pocket')
        .map(([time, , x, y, , number]) => {
            const frame = clip.frames[Math.floor(time / clip.interval)];
            const last = frame?.find((ball) => ball[0] === number);
            return { number, time, x, y, last };
        });
    const end = Math.max(duration, ...pockets.map(({ time }) => time + 120));

    function sample(time: number) {
        const poses: BallPose[] = [];
        const segment = segments[Math.floor(time / clip.interval)];
        let rollEnergy = 0;
        let rollPosition = 0;

        if (time < duration && segment) {
            const progress = Math.min(
                1,
                (time - segment.time) / Math.max(1, segment.segmentDuration),
            );
            for (const path of segment.paths) {
                const { number, dx, dy, orientation } = path;
                if (
                    !path.moving &&
                    pockets.some(
                        (pocket) =>
                            pocket.number === number && time >= pocket.time,
                    )
                )
                    continue;
                const x = path.x + dx * progress;
                const y = path.y + dy * progress;
                const speed =
                    (Math.hypot(dx, dy) * 1000) /
                    Math.max(1, segment.segmentDuration);
                const energy = Math.max(0, speed - 10);
                rollEnergy += energy;
                rollPosition += energy * x;
                poses.push({
                    ball: [number, x, y],
                    orientation: orient(
                        orientation,
                        dx * progress,
                        dy * progress,
                    ),
                });
            }
        } else {
            for (const ball of clip.frames[clip.frames.length - 1]) {
                poses.push({
                    ball,
                    orientation: rolls.get(ball[0]) ?? upright,
                });
            }
        }

        for (const { time: pocketTime, number, x, y, last } of pockets) {
            const progress = (time - pocketTime) / 120;
            if (progress < 0 || progress >= 1) continue;
            const fromX = last?.[1] ?? x;
            const fromY = last?.[2] ?? y;
            poses.push({
                ball: [
                    number,
                    fromX + (x - fromX) * progress,
                    fromY + (y - fromY) * progress,
                ],
                orientation: orient(
                    captured.get(number) ?? upright,
                    (x - fromX) * progress,
                    (y - fromY) * progress,
                ),
                drop: progress,
            });
        }

        return {
            poses,
            rollEnergy,
            rollPosition: rollEnergy > 0 ? rollPosition / rollEnergy : 500,
        };
    }

    return { sample, end, settled: rolls };
}

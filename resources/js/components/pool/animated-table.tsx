import type { ComponentProps } from 'react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { createShotAudio } from './audio';
import type { BallPose, Orientation } from './rolling';
import { bakeMotion, upright } from './rolling';
import { PoolTable } from './table';
import type { Motion } from './types';

type Props = ComponentProps<typeof PoolTable> & {
    motion: Motion | null;
    onFinish: () => void;
    sound: boolean;
};

export function AnimatedPoolTable({
    motion,
    onFinish,
    sound,
    ...table
}: Props) {
    const [frame, setFrame] = useState<{
        motion: Motion;
        poses: BallPose[];
        settled?: Map<number, Orientation>;
    }>();
    const previous = useRef(new Map<number, Orientation>());
    const finish = useEffectEvent(onFinish);
    const soundEnabled = useEffectEvent(() => sound && !document.hidden);

    useEffect(() => {
        if (!motion) return;
        const clip = motion;
        const { sample, end, settled } = bakeMotion(clip, previous.current);
        const sounds =
            clip.sounds ??
            (clip.frames[0][0]
                ? [
                      [
                          0,
                          'cue',
                          clip.frames[0][0][1],
                          clip.frames[0][0][2],
                          0.65,
                          0,
                      ] as const,
                  ]
                : []);
        const started = performance.now();
        let ticket = 0;
        let cue = 0;
        let audio = soundEnabled() ? createShotAudio() : null;
        let complete = false;

        function draw(now: number) {
            const time = Math.max(0, now - started);
            const audible = soundEnabled();
            if (!audible && audio) {
                audio.stop();
                audio = null;
            }
            if (audible && !audio) audio = createShotAudio();
            while (cue < sounds.length && sounds[cue][0] <= time + 10) {
                const event = sounds[cue++];
                if (event[0] + 70 >= time)
                    audio?.event([...event], event[0] - time);
            }
            if (time >= end) {
                complete = true;
                previous.current = settled;
                setFrame({ motion: clip, poses: [], settled });
                audio?.stop(true);
                finish();
                return;
            }

            const { poses, rollEnergy, rollPosition } = sample(time);
            audio?.roll(rollEnergy, rollPosition);
            setFrame({ motion: clip, poses });
            ticket = window.requestAnimationFrame(draw);
        }
        ticket = window.requestAnimationFrame(draw);

        return () => {
            window.cancelAnimationFrame(ticket);
            if (!complete) audio?.stop();
        };
    }, [motion]);

    const poses = motion
        ? frame?.motion === motion && !frame.settled
            ? frame.poses
            : motion.frames[0].map((ball) => ({
                  ball,
                  orientation: frame?.settled?.get(ball[0]) ?? upright,
              }))
        : table.balls.map((ball) => ({
              ball,
              orientation: frame?.settled?.get(ball[0]) ?? upright,
          }));

    return (
        <PoolTable
            {...table}
            balls={motion ? poses.map(({ ball }) => ball) : table.balls}
            poses={poses}
            aiming={table.aiming && !motion}
            placement={motion ? null : table.placement}
        />
    );
}

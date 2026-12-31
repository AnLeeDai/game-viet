import { useEffect, useEffectEvent, useState } from 'react';
import type { LiengGame } from './types';

export function useSecondsUntil(
    deadline: number | null | undefined,
    serverTime: number | undefined,
) {
    const [clock, setClock] = useState<{ deadline: number; seconds: number }>();

    useEffect(() => {
        if (deadline == null || serverTime === undefined) return;
        const currentDeadline = deadline;
        const end = performance.now() + currentDeadline * 1000 - serverTime;
        function update() {
            const seconds = Math.max(
                0,
                Math.ceil((end - performance.now()) / 1000),
            );
            setClock((previous) =>
                previous?.deadline === currentDeadline &&
                previous.seconds === seconds
                    ? previous
                    : { deadline: currentDeadline, seconds },
            );
        }
        update();
        const timer = window.setInterval(update, 125);
        return () => window.clearInterval(timer);
    }, [deadline, serverTime]);

    return clock && clock.deadline === deadline ? clock.seconds : undefined;
}

export function useTurnClock(game: LiengGame | null, onTick: () => void) {
    const deadline = game?.deadline;
    const ownTurn = game != null && game.viewer === game.turn;
    const remaining = useSecondsUntil(deadline, game?.serverTime);
    const tick = useEffectEvent(onTick);
    useEffect(() => {
        if (
            ownTurn &&
            remaining !== undefined &&
            remaining > 0 &&
            remaining <= 5
        )
            tick();
    }, [deadline, ownTurn, remaining]);

    return remaining;
}

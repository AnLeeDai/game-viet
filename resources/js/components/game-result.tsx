import { Flag, Handshake, LogOut, Trophy } from 'lucide-react';
import { useEffect, useEffectEvent, useRef } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/components';
import type { GameOutcome } from '@/components/game-result-audio';
import { coinAmount, VietcoinMatchNotice } from '@/components/vietcoin';
import type { Wager } from '@/components/vietcoin';

export type GameResult = {
    id: string;
    outcome: GameOutcome;
    reason: string;
    winnerName?: string;
};

const outcomes = {
    win: { title: 'Bạn thắng', icon: Trophy },
    loss: { title: 'Bạn thua', icon: Flag },
    draw: { title: 'Ván hòa', icon: Handshake },
} as const;

// Keep the sound guard on the match page, even while a rematch is pending.
export function useResultSound(
    result: GameResult | null,
    onSound: (outcome: GameOutcome) => void,
) {
    const sounded = useRef<string | undefined>(undefined);
    const sound = useEffectEvent(onSound);
    const id = result?.id;
    const outcome = result?.outcome;
    useEffect(() => {
        if (!id || !outcome || sounded.current === id) return;
        function announce() {
            if (document.hidden || !id || !outcome || sounded.current === id)
                return;
            sounded.current = id;
            sound(outcome);
        }
        announce();
        document.addEventListener('visibilitychange', announce);
        return () => document.removeEventListener('visibilitychange', announce);
    }, [id, outcome]);
}

export function GameResultPanel({
    result,
    wager,
    net,
    guestReward,
    onExit,
    disabled,
    exiting,
    children,
    actions,
}: {
    result: GameResult;
    wager?: Wager | null;
    net?: number;
    guestReward: number | null;
    onExit: () => void;
    disabled?: boolean;
    exiting: boolean;
    children?: ReactNode;
    actions?: ReactNode;
}) {
    const { title, icon: Icon } = outcomes[result.outcome];
    const change =
        net ??
        (wager && wager.status !== 'held'
            ? wager.payout - wager.stake
            : undefined);
    return (
        <section
            className="game-result"
            data-outcome={result.outcome}
            aria-label="Kết quả ván"
        >
            <div className="game-result-info">
                <div role="status">
                    <strong className="game-result-title">
                        <Icon size={19} aria-hidden />
                        {result.winnerName
                            ? result.winnerName + ' thắng'
                            : title}
                    </strong>
                    {change !== undefined && (
                        <strong
                            className="game-result-net"
                            data-sign={Math.sign(change)}
                        >
                            {change > 0 ? '+' : ''}
                            {coinAmount(change)}
                        </strong>
                    )}
                    <p>{result.reason}</p>
                </div>
                {guestReward && result.outcome === 'win' ? (
                    <VietcoinMatchNotice
                        wager={null}
                        guestReward={guestReward}
                    />
                ) : null}
                {children}
            </div>
            <div className="game-result-actions">
                {actions}
                <Button
                    size="sm"
                    icon={LogOut}
                    variant="outline"
                    loading={exiting}
                    disabled={disabled}
                    onClick={onExit}
                >
                    Thoát
                </Button>
            </div>
        </section>
    );
}

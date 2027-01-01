import { Flag, Handshake, LogOut, Trophy } from 'lucide-react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button, Modal, ModalClose } from '@/components';
import type { GameOutcome } from '@/components/game-result-audio';
import { GameBalance, VietcoinMatchNotice } from '@/components/vietcoin';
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

export function GameResultDialog({
    result,
    wager,
    guestReward,
    onSound,
    onExit,
    onDismiss,
    exitDisabled,
    exiting,
    children,
    replay,
}: {
    result: GameResult | null;
    wager: Wager | null;
    guestReward: number | null;
    onSound: (outcome: GameOutcome) => void;
    onExit: () => void;
    onDismiss?: () => void;
    exitDisabled?: boolean;
    exiting?: boolean;
    children?: ReactNode;
    replay?: ReactNode;
}) {
    const [dismissed, setDismissed] = useState<string>();
    const sounded = useRef<string | undefined>(undefined);
    const sound = useEffectEvent(onSound);
    const id = result?.id;
    const outcome = result?.outcome;
    const open = id !== undefined && id !== dismissed;

    useEffect(() => {
        if (!open || !id || !outcome || sounded.current === id) return;

        function announce() {
            if (document.hidden || !id || !outcome || sounded.current === id)
                return;
            sounded.current = id;
            sound(outcome);
        }

        announce();
        document.addEventListener('visibilitychange', announce);
        return () => document.removeEventListener('visibilitychange', announce);
    }, [id, outcome, open]);

    if (!result) return null;
    const { title, icon: Icon } = outcomes[result.outcome];
    return (
        <Modal
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    setDismissed(result.id);
                    onDismiss?.();
                }
            }}
            title={
                <span className="game-result-title">
                    {' '}
                    <span
                        className="game-result-icon"
                        data-outcome={result.outcome}
                        aria-hidden="true"
                    >
                        <Icon size={29} strokeWidth={1.8} />
                    </span>
                    {result.winnerName ? `${result.winnerName} thắng` : title}
                </span>
            }
            description={result.reason}
            size="sm"
            className="game-result-dialog"
            footer={
                <>
                    <Button
                        variant="outline"
                        icon={LogOut}
                        disabled={exitDisabled}
                        loading={exiting}
                        onClick={onExit}
                    >
                        Thoát
                    </Button>
                    <ModalClose asChild>
                        <Button
                            variant={replay ? 'outline' : 'primary'}
                            disabled={exiting}
                        >
                            Xem bàn
                        </Button>
                    </ModalClose>
                </>
            }
        >
            <GameBalance />
            <VietcoinMatchNotice wager={wager} guestReward={guestReward} />
            {children}
            {replay}
        </Modal>
    );
}

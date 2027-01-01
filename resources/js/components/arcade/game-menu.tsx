import { ArrowLeft, CircleAlert, Gamepad2, LogOut, Menu } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button, Modal, ModalClose } from '@/components';
import { coinAmount, GameBalance } from '@/components/vietcoin';

type Props = {
    name: string;
    mode: 'computer' | 'local' | 'online';
    compact?: boolean;
    stake?: number;
    prompt?: string;
    openOnEntry?: boolean;
    playing: boolean;
    busy: boolean;
    onBack: () => void;
    leaveWarning?: string;
    tools: ReactNode;
    children: ReactNode;
};

export function GameMenu({
    name,
    mode,
    compact,
    stake,
    prompt,
    openOnEntry,
    playing,
    busy,
    onBack,
    leaveWarning,
    tools,
    children,
}: Props) {
    const online = mode === 'online';
    const modeName = online
        ? 'Đấu online'
        : mode === 'local'
          ? 'Hai người'
          : 'Đấu máy';
    const destination = online ? 'Về sảnh' : 'Quay lại';
    const backButton = (
        <Button
            className="game-back"
            variant="outline"
            icon={ArrowLeft}
            aria-label={destination}
            title={online ? 'Về sảnh ' + name : 'Về danh sách game'}
            onClick={playing ? undefined : onBack}
            disabled={!playing && busy}
        >
            <span>{destination}</span>
        </Button>
    );
    const back = playing ? (
        <Modal
            size="sm"
            title={'Rời ván ' + name + '?'}
            description={
                leaveWarning ??
                (stake
                    ? 'Rời ván lúc này được tính là đầu hàng. Bạn có thể mất ' +
                      coinAmount(stake) +
                      ' đang cược.'
                    : online
                      ? 'Bạn sẽ rời phòng và bỏ ván đang chơi.'
                      : 'Ván đang chơi sẽ kết thúc khi bạn rời bàn.')
            }
            trigger={backButton}
            footer={
                <>
                    <ModalClose asChild>
                        <Button variant="outline">Ở lại bàn</Button>
                    </ModalClose>
                    <ModalClose asChild>
                        <Button
                            icon={LogOut}
                            variant="danger"
                            disabled={busy}
                            onClick={onBack}
                        >
                            Rời ván
                        </Button>
                    </ModalClose>
                </>
            }
        >
            <GameBalance />
        </Modal>
    ) : (
        backButton
    );
    const summary = (
        <div className="game-menu-summary">
            <strong>
                <Gamepad2 aria-hidden size={18} />
                {modeName}
            </strong>
            <span className="menu-stake">
                {stake ? 'Cọc ' + coinAmount(stake) : 'Không cược'}
            </span>
            <GameBalance />
        </div>
    );
    return (
        <header className="game-bar">
            {back}
            {!compact && (
                <div className="game-bar-name">
                    <h1>{name}</h1>
                    <span>{modeName}</span>
                </div>
            )}
            {!compact && !!stake && (
                <span className="game-bar-stake">Cọc {coinAmount(stake)}</span>
            )}
            <GameBalance />
            <Modal
                title={'Menu · ' + name}
                className="game-menu"
                size="lg"
                padding="md"
                defaultOpen={openOnEntry}
                trigger={
                    <Button
                        className="game-menu-trigger"
                        icon={prompt ? CircleAlert : Menu}
                        variant={prompt ? 'accent' : 'outline'}
                        aria-label={
                            prompt ? 'Menu · ' + prompt : 'Menu trò chơi'
                        }
                        title={prompt ?? 'Menu trò chơi'}
                    >
                        <span>{prompt ?? 'Menu'}</span>
                    </Button>
                }
            >
                <div className="game-menu-body">
                    <div className="game-menu-tools">
                        {online && summary}
                        {tools}
                        {(!online || !playing) && back}
                    </div>
                    <div className="game-menu-actions">
                        {!online && summary}
                        {children}
                    </div>
                </div>
            </Modal>
        </header>
    );
}

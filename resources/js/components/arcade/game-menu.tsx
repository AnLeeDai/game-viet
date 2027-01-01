import { usePage } from '@inertiajs/react';
import { CircleAlert, Coins, Menu, Gamepad2 } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button, Modal } from '@/components';
import { coinAmount } from '@/components/vietcoin';

type Props = {
    name: string;
    mode: 'computer' | 'local' | 'online';
    compact?: boolean;
    stake?: number;
    prompt?: string;
    openOnEntry?: boolean;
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
    tools,
    children,
}: Props) {
    const { vietcoinBalance } = usePage().props;
    const modeName =
        mode === 'online'
            ? 'Đấu online'
            : mode === 'local'
              ? 'Hai người'
              : 'Đấu máy';
    const trigger = (
        <Button
            className={compact ? 'phone-table-trigger' : 'game-menu-trigger'}
            icon={prompt ? CircleAlert : Menu}
            variant={prompt ? 'accent' : 'outline'}
            aria-label={prompt ? 'Menu · ' + prompt : 'Menu trò chơi'}
            title="Menu trò chơi"
        >
            {prompt ?? 'Menu'}
        </Button>
    );
    const menu = (
        <Modal
            title={'Menu · ' + name}
            className="game-menu"
            size="lg"
            padding="md"
            defaultOpen={openOnEntry}
            trigger={trigger}
        >
            <div className="game-menu-body">
                <div className="game-menu-tools">
                    <div className="game-menu-summary">
                        <strong>
                            <Gamepad2 aria-hidden size={18} />
                            {modeName}
                        </strong>
                        {vietcoinBalance != null && (
                            <span>
                                <Coins aria-hidden size={16} />{' '}
                                {coinAmount(vietcoinBalance)}
                            </span>
                        )}
                    </div>
                    {tools}
                </div>
                <div className="game-menu-actions">{children}</div>
            </div>
        </Modal>
    );
    if (compact) return menu;
    return (
        <header className="game-bar">
            <div className="game-bar-name">
                <Gamepad2 aria-hidden size={22} />
                <h1>{name}</h1>
                <span>{modeName}</span>
            </div>
            {!!stake && (
                <span className="game-bar-stake">
                    <Coins aria-hidden size={15} /> {coinAmount(stake)}
                </span>
            )}
            {menu}
        </header>
    );
}

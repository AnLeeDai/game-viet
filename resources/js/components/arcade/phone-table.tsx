import { usePage } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import {
    ArrowLeft,
    CircleAlert,
    Menu,
    RotateCw,
    Smartphone,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useState, useSyncExternalStore } from 'react';
import { Button, Modal, Stack, Text } from '@/components';
import { coinAmount } from '@/components/vietcoin';

const portrait =
    '(any-pointer: coarse) and (orientation: portrait) and (max-width: 600px)';
const landscape =
    '(any-pointer: coarse) and (orientation: landscape) and (max-height: 600px) and (max-width: 1100px)';

function subscribe(update: () => void) {
    const media = [window.matchMedia(portrait), window.matchMedia(landscape)];
    media.forEach((query) => query.addEventListener('change', update));
    return () =>
        media.forEach((query) => query.removeEventListener('change', update));
}

function screenMode() {
    if (window.matchMedia(portrait).matches) return 'portrait';
    if (window.matchMedia(landscape).matches) return 'landscape';
    return 'desktop';
}

export function useTableScreen() {
    return useSyncExternalStore(subscribe, screenMode, () => 'desktop');
}

// Keep the table mounted throughout rotation. Online clocks, room polling and
// the existing solo lease continue while the user turns the device.
export function RotatePhone({
    name,
    live,
    online,
    busy,
    onLeave,
}: {
    name: string;
    live: boolean;
    online: boolean;
    busy: boolean;
    onLeave: () => void;
}) {
    const [confirm, setConfirm] = useState(false);
    return (
        <Dialog.Root open>
            <Dialog.Portal>
                <Dialog.Overlay className="phone-rotate-overlay" />
                <Dialog.Content
                    className="phone-rotate"
                    onOpenAutoFocus={(e) => e.preventDefault()}
                >
                    <div className="phone-illustration" aria-hidden="true">
                        <Smartphone size={60} strokeWidth={1.6} />
                        <RotateCw size={30} />
                    </div>
                    <span>{name}</span>
                    <Dialog.Title>Xoay ngang điện thoại</Dialog.Title>
                    <Dialog.Description>
                        {live
                            ? 'Xoay ngang để tiếp tục ván đang chơi.'
                            : 'Xoay ngang để nhìn trọn bàn và các nút chơi.'}{' '}
                        Nếu màn hình vẫn đứng, hãy tắt khóa xoay màn hình.
                    </Dialog.Description>
                    {live && online && (
                        <p>Ván online vẫn tiếp tục khi bạn xoay máy.</p>
                    )}
                    {live && confirm ? (
                        <Stack gap="sm">
                            <p>
                                Rời bàn lúc này có thể khiến bạn mất tiền cược.
                            </p>
                            <Button
                                variant="danger"
                                disabled={busy}
                                onClick={onLeave}
                            >
                                Xác nhận rời bàn
                            </Button>
                            <Button
                                variant="outline"
                                onClick={() => setConfirm(false)}
                            >
                                Ở lại bàn
                            </Button>
                        </Stack>
                    ) : (
                        <Button
                            variant="outline"
                            icon={ArrowLeft}
                            disabled={busy}
                            onClick={() =>
                                live ? setConfirm(true) : onLeave()
                            }
                        >
                            {live
                                ? 'Rời bàn'
                                : online
                                  ? 'Về sảnh'
                                  : 'Về danh sách game'}
                        </Button>
                    )}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}

export function TableMenu({
    name,
    notice,
    children,
}: {
    name: string;
    notice?: string;
    children: ReactNode;
}) {
    const { vietcoinBalance } = usePage().props;
    return (
        <Modal
            title={name}
            className="phone-table-menu"
            defaultOpen={Boolean(notice)}
            trigger={
                <Button
                    className="phone-table-trigger"
                    icon={notice ? CircleAlert : Menu}
                    variant={notice ? 'accent' : 'outline'}
                    aria-label="Tùy chọn bàn chơi"
                >
                    Tùy chọn
                </Button>
            }
        >
            {vietcoinBalance != null && (
                <Text size="sm">Số dư · {coinAmount(vietcoinBalance)}</Text>
            )}
            {children}
        </Modal>
    );
}

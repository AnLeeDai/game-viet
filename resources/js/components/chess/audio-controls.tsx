import { Headphones, SlidersHorizontal, Volume2, VolumeX } from 'lucide-react';
import { Button, Modal, Slider, Stack } from '@/components';
import type { useChessSound } from './use-chess-sound';

type AudioControlsProps = {
    sound: ReturnType<typeof useChessSound>;
    gameName?: string;
};

export function AudioControls({
    sound,
    gameName = 'Cờ vua',
}: AudioControlsProps) {
    const { preferences, toggleMute, setVolume, playSound } = sound;

    return (
        <Stack direction="row" wrap={false} gap="xs">
            <Button
                size="sm"
                variant="outline"
                iconOnly
                icon={preferences.muted ? VolumeX : Volume2}
                title={preferences.muted ? 'Bật âm thanh' : 'Tắt âm thanh'}
                aria-label="Âm thanh"
                aria-pressed={!preferences.muted}
                onClick={toggleMute}
            />
            <Modal
                title={`Âm thanh ${gameName}`}
                description="Chỉnh nhạc nền và hiệu ứng riêng. Thay đổi được lưu trên trình duyệt này."
                size="sm"
                trigger={
                    <Button
                        size="sm"
                        variant="outline"
                        iconOnly
                        icon={SlidersHorizontal}
                        title="Cài đặt âm thanh"
                        aria-label="Cài đặt âm thanh"
                        onClick={() => playSound('ui')}
                    />
                }
                footer={
                    <Button
                        size="sm"
                        variant="outline"
                        icon={Headphones}
                        disabled={
                            preferences.muted || preferences.effects === 0
                        }
                        onClick={() => playSound('capture')}
                    >
                        Nghe thử hiệu ứng
                    </Button>
                }
            >
                <Stack gap="md">
                    <Slider
                        label="Nhạc nền"
                        value={preferences.music}
                        formatValue={(value) => `${value}%`}
                        onChange={(event) =>
                            setVolume(
                                'music',
                                event.currentTarget.valueAsNumber,
                            )
                        }
                    />
                    <Slider
                        label="Hiệu ứng"
                        value={preferences.effects}
                        formatValue={(value) => `${value}%`}
                        onChange={(event) =>
                            setVolume(
                                'effects',
                                event.currentTarget.valueAsNumber,
                            )
                        }
                    />
                </Stack>
            </Modal>
        </Stack>
    );
}

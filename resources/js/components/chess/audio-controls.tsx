import { Headphones, SlidersHorizontal, Volume2, VolumeX } from 'lucide-react';
import { Button, Modal, Slider, Stack } from '@/components';
import type { AudioPreferences } from '@/components/arcade/audio-preferences';

type AudioControlsProps = {
    sound: {
        preferences: AudioPreferences;
        toggleMute: () => void;
        setVolume: (level: number) => void;
        playSound: (cue: 'ui' | 'capture') => void;
    };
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
                aria-label={preferences.muted ? 'Bật âm thanh' : 'Tắt âm thanh'}
                aria-pressed={!preferences.muted}
                onClick={toggleMute}
            />
            <Modal
                title={`Âm thanh ${gameName}`}
                description="Âm lượng hiệu ứng được lưu trên trình duyệt này."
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
                <Slider
                    label="Hiệu ứng"
                    value={preferences.effects}
                    formatValue={(value) => `${value}%`}
                    onChange={(event) =>
                        setVolume(event.currentTarget.valueAsNumber)
                    }
                />
            </Modal>
        </Stack>
    );
}

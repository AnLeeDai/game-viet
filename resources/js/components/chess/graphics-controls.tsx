import { Palette } from 'lucide-react';
import { Button, Modal, Select, Stack } from '@/components';
import { graphicsOptions, setGraphicsPreference } from './graphics-preferences';
import type { GraphicsGame, GraphicsPreferences } from './graphics-preferences';

const styles = {
    chess: { board: graphicsOptions.board, pieces: graphicsOptions.pieces },
    xiangqi: {
        board: [
            { value: 'walnut', label: 'Gỗ sáng' },
            { value: 'marble', label: 'Đá ngọc' },
            { value: 'slate', label: 'Phiến đá đêm' },
        ],
        pieces: [
            { value: 'classic', label: 'Ngà khắc đỏ đen' },
            { value: 'alloy', label: 'Bạc và đồng' },
            { value: 'jade', label: 'Ngọc lam và hổ phách' },
        ],
    },
    pool: {
        board: [
            { value: 'walnut', label: 'Nỉ xanh lục' },
            { value: 'marble', label: 'Nỉ xanh lam' },
            { value: 'slate', label: 'Nỉ đỏ rượu' },
        ],
        pieces: [
            { value: 'classic', label: 'Bi bóng cổ điển' },
            { value: 'alloy', label: 'Bi ánh kim' },
            { value: 'jade', label: 'Bi phủ mờ' },
        ],
    },
    lieng: {
        board: [
            { value: 'walnut', label: 'Nỉ xanh lục' },
            { value: 'marble', label: 'Nỉ xanh lam' },
            { value: 'slate', label: 'Nỉ đỏ rượu' },
        ],
        pieces: [
            { value: 'classic', label: 'Bài ngà cổ điển' },
            { value: 'alloy', label: 'Bài bạch kim' },
            { value: 'jade', label: 'Bài ngọc lục' },
        ],
    },
};

export function GraphicsControls({
    game,
    graphics,
}: {
    game: GraphicsGame;
    graphics: GraphicsPreferences;
}) {
    const options = {
        ...graphicsOptions,
        ...styles[game === 'phom' || game === 'poker' ? 'lieng' : game],
    };
    const settings: { setting: keyof GraphicsPreferences; label: string }[] = [
        { setting: 'backdrop', label: 'Phông cảnh' },
        { setting: 'board', label: 'Mặt bàn' },
        {
            setting: 'pieces',
            label:
                game === 'pool'
                    ? 'Bộ bi'
                    : game === 'lieng' || game === 'phom' || game === 'poker'
                      ? 'Bộ bài'
                      : 'Bộ quân cờ',
        },
        { setting: 'detail', label: 'Chất lượng' },
    ];

    return (
        <Modal
            title="Cài đặt đồ họa"
            size="sm"
            description="Thay đổi áp dụng ngay và được lưu trên trình duyệt."
            trigger={
                <Button
                    size="sm"
                    variant="outline"
                    icon={Palette}
                    iconOnly
                    aria-label="Cài đặt đồ họa"
                    title="Cài đặt đồ họa"
                />
            }
        >
            <Stack gap="sm">
                {settings.map(({ setting, label }) => (
                    <Select
                        key={setting}
                        label={label}
                        size="sm"
                        value={graphics[setting]}
                        options={options[setting]}
                        onValueChange={(value) =>
                            setGraphicsPreference(game, setting, value)
                        }
                    />
                ))}
            </Stack>
        </Modal>
    );
}

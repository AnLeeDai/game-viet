import { CircleHelp } from 'lucide-react';
import { Button, Modal, Stack, Text } from '@/components';

export function XiangqiRules() {
    return (
        <Modal
            title="Luật Cờ tướng"
            size="sm"
            trigger={
                <Button
                    size="sm"
                    variant="outline"
                    icon={CircleHelp}
                    iconOnly
                    aria-label="Luật Cờ tướng"
                    title="Luật Cờ tướng"
                />
            }
        >
            <Stack gap="sm">
                <Text size="sm">
                    Đỏ đi trước. Chọn quân rồi chạm vào giao điểm được đánh dấu.
                </Text>
                <Text size="sm">
                    Pháo ăn quân qua đúng một quân làm ngòi. Mã và Tượng có thể
                    bị cản. Tượng ở bên nhà, Tốt qua sông được đi ngang. Tướng
                    và Sĩ ở trong cung, hai Tướng luôn phải có quân ngăn nếu
                    cùng cột.
                </Text>
                <Text size="sm">
                    Bên bị chiếu hết hoặc hết nước hợp lệ sẽ thua. Nếu thế cờ
                    lặp ba lần, bên liên tục chiếu một chiều sẽ thua, các trường
                    hợp lặp còn lại được tính hòa. Ván cũng hòa sau 50 lượt mỗi
                    bên liên tiếp không ăn quân.
                </Text>
            </Stack>
        </Modal>
    );
}

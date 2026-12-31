# Giao diện dùng chung

Import các thành phần từ `@/components` và ghép chúng trong từng trang. Thêm thành phần dùng lại được vào thư mục này và export qua `index.ts`.

Mở `/ui-libarary` trong ứng dụng để thử các thành phần và xem giá trị biểu mẫu ngay trên trang.

```tsx
import {
    Button,
    Card,
    Container,
    DateSelect,
    Input,
    toast,
} from '@/components';

export function GameForm() {
    return (
        <Container size="sm">
            <Card title="Thông tin trò chơi">
                <Input label="Tên trò chơi" name="name" />
                <DateSelect label="Ngày phát hành" name="released_at" />
                <Button
                    onClick={() =>
                        toast('Đây là thông báo mẫu', { variant: 'success' })
                    }
                >
                    Hiện thông báo
                </Button>
            </Card>
        </Container>
    );
}
```

- `Input`, `Select`, `MultiSelect`, `DateSelect` và `Slider` nhận `label`, `description` và `error`. Các trường hỗ trợ thuộc tính HTML như `name`, `required` và `disabled`.
- `Select` và `RadioGroup` nhận `options` gồm `value`, `label` và `disabled` tùy chọn. Dùng `onValueChange` để nhận lựa chọn từ `Select` hoặc lịch `DateSelect`. Ngày có dạng `YYYY-MM-DD`. `Slider` dùng `min`, `max` và `step`.
- `Modal` nhận `trigger`, `title`, `description` và `footer`. Dùng `ModalClose` với `asChild` để nút ở footer đóng hộp thoại. `ToastViewport` được gắn ở cấp ứng dụng.
- Khung ứng dụng dùng `Container` toàn chiều rộng với `gutter={false}`. Từng trang có thể lồng `Container` để giới hạn chiều rộng và tạo lề phù hợp.
- Dùng React Hook Form để kiểm tra dữ liệu. Kết nối `Input` và `Checkbox` bằng `register`, các trường điều khiển bằng `Controller`, rồi truyền thông báo lỗi vào prop `error`. Với biểu mẫu gửi lên Laravel, `useValidatedForm` nối `handleSubmit` với Inertia và đưa lỗi máy chủ về từng trường qua `setError`.

`MultiSelect` nhận `options` giống `Select` và nhận một mảng chuỗi qua `value` hoặc `defaultValue`. `onValueChange` trả về toàn bộ các giá trị đang được chọn. Đọc các giá trị biểu mẫu bằng `FormData.getAll('platforms[]')` khi dùng `name="platforms[]"`.

## Kích thước và khoảng cách

Các component có sẵn kích thước và khoảng cách mặc định. Dùng props khi cần chỉnh từng trường hợp.

| Prop      | Giá trị                              | Dùng cho                                                                                                              |
| --------- | ------------------------------------ | --------------------------------------------------------------------------------------------------------------------- |
| `size`    | `sm`, `md`, `lg`                     | Kích thước điều khiển, modal và toast. `Card` và `Container` còn có `full`.                                           |
| `gap`     | `none`, `xs`, `sm`, `md`, `lg`, `xl` | Khoảng cách giữa các component trong `Stack`, `Grid`, `Container` và các phần trong card, biểu mẫu, modal hoặc toast. |
| `padding` | Cùng thang với `gap`                 | Lề trong của `Card` và `Modal`. Với `Container`, đây là lề trên dưới.                                                 |

```tsx
<Stack direction="row" gap="sm">
    <Button size="sm" variant="outline">
        Hủy
    </Button>
    <Button>Lưu</Button>
</Stack>
```

`Grid` hỗ trợ `columns` và `breakpoint` để tự chuyển về một cột trên màn hình nhỏ. `Button` hỗ trợ `fullWidth`, `iconOnly` và `asChild` cho liên kết. `Slider` nhận `formatValue` khi cần hiển thị giá trị. Trang `/ui-libarary` có ví dụ đổi trực tiếp chiều rộng và khoảng cách của `Container`.

`Button` và `Input` nhận component Lucide qua prop `icon`. `Button` nhận `loading` để hiện icon chờ và khóa nút trong lúc gửi. `Input` có sẵn icon cho email, mật khẩu, tìm kiếm, số điện thoại và liên kết.

## Màu sắc

Hệ thống dùng Instrument Sans, bảng màu trung tính và viền mảnh theo phong cách Laravel React Starter Kit. `Button` dùng `primary` cho thao tác chính, `outline` cho nút có viền, `secondary` cho nền nhẹ, `accent` cho điểm nhấn, `ghost` cho thao tác ít nổi bật và `danger` cho thao tác nguy hiểm.

Sửa token trong [palette.css](../../css/palette.css) khi cần thêm hoặc đổi màu. Các token có giá trị sáng và tối theo cài đặt hệ điều hành.

| Vai trò               | Token Tailwind                                    | Dùng cho                               |
| --------------------- | ------------------------------------------------- | -------------------------------------- |
| Nền và bề mặt         | `background`, `surface`, `subtle`                 | Trang, card, nền phụ                   |
| Chữ và đường viền     | `foreground`, `muted`, `border`                   | Chữ chính, mô tả, đường viền           |
| Hành động chính       | `primary`, `primary-hover`, `on-primary`, `focus` | Nút chính và chỉ báo bàn phím          |
| Điểm nhấn             | `accent`, `on-accent`, `primary-soft`             | Đỏ thương hiệu và nền của lựa chọn     |
| Hành động nguy hiểm   | `danger`, `danger-hover`, `on-danger`             | Lỗi và nút xác nhận thao tác nguy hiểm |
| Trạng thái và lớp phủ | `info`, `success`, `warning`, `overlay`           | Thông báo và nền hộp thoại             |

Dùng lớp ngữ nghĩa như `bg-surface text-foreground` hoặc biến CSS như `var(--palette-primary)`. `npm run check:palette` kiểm tra màu khai báo trực tiếp và các lớp màu mặc định thường dùng của Tailwind. Lệnh này chạy khi kiểm tra mã, build và trong CI.

## Ảnh nền Game Việt

`GameBanner` sử dụng ảnh tạo bằng ImageGen tại `public/images/ha-long-blue-hour.jpg` và bản nhẹ hơn `public/images/ha-long-blue-hour-mobile.jpg`.

> Wide cinematic game key art inspired by Vietnam’s Hạ Long Bay, with realistic limestone islands and blue-hour mist. Put the luminous horizon and ridge detail on the right, with dark, quiet space on the left for a wordmark. Charcoal, deep ocean blue and cool silver light. No text, logos, UI, people or purple.

## Ảnh bìa Cờ vua

Ảnh `public/images/games/co-vua.jpg` được tạo bằng ImageGen tích hợp.

> Original landscape 3:2 cover artwork for Game Việt's browser chess game. Cinematic photo-real tabletop still life of a carved ivory knight in the foreground and a dark walnut king set back on a dark geometric hardwood chessboard. Close, low three-quarter angle, luminous amber sidelight, deep wine-brown shadows and beautiful tactile material. Sharp silhouettes centered for good small thumbnail readability and balanced crop. Premium quiet, strategic mood with warm neutral colors, one subtle red reflection. Artwork only, no text, logos, watermark, border or interface.

## Phông cảnh bàn cờ

Hai phông cảnh được tạo bằng công cụ ImageGen tích hợp.

`resources/images/chess/lantern-study.jpg`

> Original environment plate for the playable board area of a premium browser chess game. Photorealistic cozy Vietnamese hardwood study at blue hour, close warm amber lantern glow and soft defocused dark walnut shelving, subtle old lacquer grain and deep espresso shadows. Square 1:1 framing. Reserve the center 72 percent as a subdued very dark warm-brown field with soft texture only, since a separately rendered chessboard will fill the center. Tiny atmospheric light details around outer edges, restrained realistic art direction. No chessboard, pieces, people, lettering, interface, logo, borders or watermarks.

`resources/images/chess/moon-pavilion.jpg`

> Original environment plate for the playable board area of a premium browser chess game. Photorealistic quiet stone pavilion overlooking misty karst peaks in Vietnam in moonlight, blue-black slate, dark teal air and a small restrained soft cyan reflection at the outer edges. Square 1:1 framing. The center 72 percent stays dark, quiet and free of detail as a separately rendered chessboard will fill the center, all identifiable environment detail unobtrusive and soft-focus around the far edges. No chessboard, pieces, people, lettering, interface, logo, borders or watermarks.

### Ảnh bìa Bi-a 8 bóng

Ảnh `public/images/games/bi-a.jpg` được tạo bằng ImageGen tích hợp.

> Original photoreal wide editorial game cover for an independent Vietnamese web game about eight-ball pool. A bright ivory cue ball and shiny black 8-ball and a few striped pool balls near center on lush deep teal felt, diagonal maple pool cue from the side, modern walnut billiards hall in background, subtle warm amber lighting, elegant cinematic chiaroscuro and visible fine cloth grain, 16:9 landscape composition, no text overlay, no logos, no people, no frame. Enough surrounding felt for cropping.

### Ảnh bìa Cờ tướng

Ảnh `public/images/games/co-tuong.jpg` được tạo bằng ImageGen tích hợp.

> Create an original photorealistic wide 16:9 game catalogue cover for Vietnamese Cờ tướng (xiangqi). Low oblique camera view over a traditional polished honey mahogany xiangqi board, where straight intersecting lines and the river are visible, with round ivory and reddish dark-wood flat cylindrical xiangqi discs engraved with subtle individual traditional Chinese characters in black and dark red. Focus on a red disc in central foreground. Warm amber cinema lighting, deep espresso shadows, realistic wood grain, premium understated Vietnamese game portal art. Edge-to-edge composition and subjects in central safe area for cropping. No Western chess pieces, no chessboard checkers, no human hands, no titles, no UI, no logos, no border, no watermark.

Cờ tướng dùng động cơ KuihuaFish, một bản phát triển từ Pikafish, ở phía máy chủ. Gói động cơ có kèm thông tin nguồn và giấy phép trong `node_modules/xiaokuihua-engine-xiangqi/SOURCE.md`.

### Ảnh bìa Liêng

Ảnh `public/images/games/lieng.jpg` được tạo bằng ImageGen tích hợp.

> Original cover art for a premium Vietnamese browser game of Liêng, the Vietnamese three-card game. Cinematic, realistic close-up of exactly three elegant face-down playing cards with original intricate warm copper geometric backs fanned in the foreground and a few low stacks of unbranded ivory and brick red chips nearby. Deep emerald woven table felt, fine wood and brass table rim in the background, warmly lit by a low amber pendant light. Low three-quarter camera, deep espresso shadows, tactile print and cloth. Center the main objects in a crop-safe frame. Wide 16:9 full-bleed photographic composition. No typography, no visible card ranks, no logos, no people, no watermark and no UI.

import { Head } from '@inertiajs/react';
import {
    ArrowUpRight,
    Bell,
    Gamepad2,
    Layers2,
    ListChecks,
    MousePointer2,
    Palette,
    RotateCcw,
    SlidersHorizontal,
} from 'lucide-react';
import { useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import {
    Button,
    Card,
    Checkbox,
    ColorSwatch,
    Container,
    DateSelect,
    FieldGroup,
    GameLogo,
    Grid,
    Input,
    Modal,
    ModalClose,
    MultiSelect,
    RadioGroup,
    Select,
    Slider,
    Stack,
    Text,
    toast,
} from '@/components';
import { home } from '@/routes';
import type { ChoiceOption } from '@/components';

const sections = [
    { id: 'form-controls', label: 'Biểu mẫu', icon: SlidersHorizontal },
    { id: 'buttons', label: 'Nút bấm', icon: MousePointer2 },
    { id: 'feedback', label: 'Modal và toast', icon: Bell },
    { id: 'colors', label: 'Bảng màu', icon: Palette },
    { id: 'layout', label: 'Bố cục', icon: Layers2 },
];

type LibraryOptions = {
    categories: ChoiceOption[];
    modes: ChoiceOption[];
    platforms: ChoiceOption[];
};

const toastVariants = [
    { variant: 'info', label: 'Thông tin' },
    { variant: 'success', label: 'Thành công' },
    { variant: 'warning', label: 'Cảnh báo' },
    { variant: 'error', label: 'Lỗi' },
] as const;

const containerSizes = [
    { value: 'sm', label: 'Nhỏ' },
    { value: 'md', label: 'Vừa' },
    { value: 'full', label: 'Toàn chiều rộng' },
] as const;

const componentGaps = [
    { value: 'none', label: 'Không cách' },
    { value: 'sm', label: 'Hẹp' },
    { value: 'md', label: 'Vừa' },
    { value: 'lg', label: 'Rộng' },
] as const;

type PreviewValues = {
    name: string;
    category: string;
    release_date: string;
    volume: number;
    mode: string;
    subtitles: boolean;
    platforms: string[];
};

const previewDefaults: PreviewValues = {
    name: 'Game Việt',
    category: '',
    release_date: '',
    volume: 50,
    mode: 'solo',
    subtitles: true,
    platforms: ['desktop'],
};

function FormPreview({ categories, modes, platforms }: LibraryOptions) {
    const {
        control,
        register,
        handleSubmit,
        reset,
        formState: { errors },
    } = useForm<PreviewValues>({
        defaultValues: previewDefaults,
    });
    const [preview, setPreview] = useState<string | null>(null);

    const submit = handleSubmit(
        ({ volume, subtitles, ...values }) => {
            setPreview(
                JSON.stringify(
                    {
                        ...values,
                        volume: String(volume),
                        ...(subtitles && { subtitles: 'on' }),
                    },
                    null,
                    2,
                ),
            );
        },
        () => setPreview(null),
    );

    return (
        <Card id="form-controls" title="Biểu mẫu">
            <form
                noValidate
                onSubmit={submit}
                onReset={(event) => {
                    event.preventDefault();
                    reset(previewDefaults, { keepFieldsRef: true });
                    setPreview(null);
                }}
            >
                <Stack gap="lg">
                    <Grid breakpoint="sm" gap="lg">
                        <Input
                            id="preview-name"
                            label="Tên trò chơi"
                            icon={Gamepad2}
                            defaultValue="Game Việt"
                            aria-required="true"
                            error={errors.name?.message}
                            {...register('name', {
                                validate: (value) =>
                                    Boolean(value.trim()) ||
                                    'Nhập tên trò chơi.',
                            })}
                        />
                        <Controller
                            name="category"
                            control={control}
                            rules={{
                                required:
                                    'Chọn thể loại trước khi xem dữ liệu.',
                            }}
                            render={({ field, fieldState }) => (
                                <Select
                                    id="preview-category"
                                    label="Thể loại"
                                    placeholder="Chọn thể loại"
                                    options={categories}
                                    aria-required="true"
                                    name={field.name}
                                    ref={field.ref}
                                    value={field.value}
                                    onValueChange={field.onChange}
                                    onBlur={field.onBlur}
                                    error={fieldState.error?.message}
                                />
                            )}
                        />
                        <Controller
                            name="release_date"
                            control={control}
                            render={({ field }) => (
                                <DateSelect
                                    label="Ngày phát hành"
                                    name={field.name}
                                    value={field.value}
                                    onValueChange={field.onChange}
                                />
                            )}
                        />
                        <Controller
                            name="volume"
                            control={control}
                            render={({ field }) => (
                                <Slider
                                    id="preview-volume"
                                    label="Âm lượng"
                                    min={0}
                                    max={100}
                                    step={5}
                                    formatValue={(value) => `${value}%`}
                                    {...field}
                                    onChange={(event) =>
                                        field.onChange(
                                            event.currentTarget.valueAsNumber,
                                        )
                                    }
                                />
                            )}
                        />
                        <Controller
                            name="mode"
                            control={control}
                            render={({ field }) => (
                                <RadioGroup
                                    label="Chế độ chơi"
                                    name={field.name}
                                    options={modes}
                                    value={field.value}
                                    onValueChange={field.onChange}
                                />
                            )}
                        />
                        <FieldGroup label="Tùy chọn">
                            <Checkbox
                                label="Bật phụ đề"
                                defaultChecked
                                {...register('subtitles')}
                            />
                            <Checkbox label="Đồng bộ dữ liệu" disabled />
                        </FieldGroup>
                    </Grid>
                    <Controller
                        name="platforms"
                        control={control}
                        render={({ field }) => (
                            <MultiSelect
                                label="Thiết bị hỗ trợ"
                                name="platforms[]"
                                options={platforms}
                                value={field.value}
                                onValueChange={field.onChange}
                                placeholder="Chọn thiết bị"
                            />
                        )}
                    />
                    <Stack direction="row" gap="sm">
                        <Button type="submit" icon={ListChecks}>
                            Xem dữ liệu
                        </Button>
                        <Button type="reset" variant="outline" icon={RotateCcw}>
                            Đặt lại
                        </Button>
                    </Stack>
                    <div role="status" hidden={preview === null}>
                        {preview !== null && (
                            <Card tone="subtle" padding="sm">
                                <Text
                                    as="pre"
                                    size="sm"
                                    aria-label="Dữ liệu biểu mẫu"
                                >
                                    {preview}
                                </Text>
                            </Card>
                        )}
                    </div>
                </Stack>
            </form>
            <Input
                label="Ví dụ trường báo lỗi"
                type="email"
                size="sm"
                defaultValue="game@"
                error="Nhập địa chỉ email đầy đủ."
                readOnly
            />
        </Card>
    );
}

function ButtonPreview() {
    const [lastButton, setLastButton] = useState('');

    return (
        <Card id="buttons" title="Nút bấm">
            <Stack direction="row" gap="sm">
                <Button onClick={() => setLastButton('Chính')}>Chính</Button>
                <Button
                    variant="secondary"
                    onClick={() => setLastButton('Phụ')}
                >
                    Phụ
                </Button>
                <Button variant="outline" onClick={() => setLastButton('Viền')}>
                    Viền
                </Button>
                <Button
                    variant="ghost"
                    onClick={() => setLastButton('Nút chữ')}
                >
                    Nút chữ
                </Button>
                <Button
                    variant="accent"
                    onClick={() => setLastButton('Điểm nhấn')}
                >
                    Điểm nhấn
                </Button>
                <Button
                    variant="danger"
                    onClick={() => setLastButton('Nguy hiểm')}
                >
                    Nguy hiểm
                </Button>
                <Button disabled>Vô hiệu hóa</Button>
            </Stack>
            <Stack direction="row" gap="sm">
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => setLastButton('Cỡ nhỏ')}
                >
                    Nhỏ
                </Button>
                <Button
                    variant="outline"
                    onClick={() => setLastButton('Cỡ vừa')}
                >
                    Vừa
                </Button>
                <Button
                    size="lg"
                    variant="outline"
                    onClick={() => setLastButton('Cỡ lớn')}
                >
                    Lớn
                </Button>
            </Stack>
            <Text role="status" size="sm" tone="muted">
                {lastButton ? `Đã nhấn ${lastButton}` : 'Chưa nhấn nút nào'}
            </Text>
        </Card>
    );
}

function FeedbackPreview() {
    return (
        <Card id="feedback" title="Modal và toast">
            <Stack direction="row">
                <Modal
                    trigger={<Button icon={Layers2}>Mở modal</Button>}
                    title="Xác nhận thử nghiệm"
                    description="Nhấn Escape hoặc dùng các nút bên dưới để đóng."
                    size="sm"
                    footer={
                        <>
                            <ModalClose asChild>
                                <Button variant="outline">Hủy</Button>
                            </ModalClose>
                            <ModalClose asChild>
                                <Button
                                    onClick={() =>
                                        toast('Đã xác nhận', {
                                            variant: 'success',
                                        })
                                    }
                                >
                                    Xác nhận
                                </Button>
                            </ModalClose>
                        </>
                    }
                />
            </Stack>
            <Stack direction="row" gap="sm">
                {toastVariants.map(({ variant, label }) => (
                    <Button
                        key={variant}
                        size="sm"
                        variant="outline"
                        onClick={() => toast(label, { variant })}
                    >
                        {label}
                    </Button>
                ))}
            </Stack>
        </Card>
    );
}

function ColorsPreview() {
    return (
        <Card id="colors" title="Bảng màu">
            <Grid columns={3} gap="sm" breakpoint="sm">
                <ColorSwatch tone="primary" label="Màu chính" />
                <ColorSwatch tone="accent" label="Điểm nhấn" />
                <ColorSwatch tone="surface" label="Bề mặt" />
            </Grid>
        </Card>
    );
}

function LayoutPreview() {
    const [size, setSize] =
        useState<(typeof containerSizes)[number]['value']>('sm');
    const [gap, setGap] =
        useState<(typeof componentGaps)[number]['value']>('md');

    return (
        <Card id="layout" title="Card và Container">
            <Grid breakpoint="sm">
                <Select
                    label="Chiều rộng Container"
                    options={containerSizes}
                    value={size}
                    onValueChange={(value) => {
                        const option = containerSizes.find(
                            (item) => item.value === value,
                        );
                        if (option) {
                            setSize(option.value);
                        }
                    }}
                />
                <Select
                    label="Khoảng cách giữa component"
                    options={componentGaps}
                    value={gap}
                    onValueChange={(value) => {
                        const option = componentGaps.find(
                            (item) => item.value === value,
                        );
                        if (option) setGap(option.value);
                    }}
                />
            </Grid>
            <Card tone="subtle" padding="sm">
                <Container size={size} gap={gap}>
                    <Card tone="primary" padding="md">
                        <Text size="sm" weight="semibold" align="center">
                            Container
                        </Text>
                    </Card>
                    <Card padding="sm">
                        <Text size="sm" align="center">
                            Component kế tiếp
                        </Text>
                    </Card>
                </Container>
            </Card>
        </Card>
    );
}

export default function UiLibarary({ options }: { options: LibraryOptions }) {
    return (
        <>
            <Head title="Thư viện giao diện" />
            <header className="library-header">
                <Container>
                    <Stack
                        direction="row"
                        justify="between"
                        wrap={false}
                        className="library-toolbar"
                    >
                        <a href={home.url()} className="portal-logo-link">
                            <GameLogo />
                        </a>
                        <Button asChild variant="outline" size="sm">
                            <a href={home.url()}>
                                Trang chủ{' '}
                                <ArrowUpRight size={15} aria-hidden="true" />
                            </a>
                        </Button>
                    </Stack>
                </Container>
            </header>
            <Container className="library-shell" padding="xl">
                <Stack className="library-intro" gap="xs">
                    <Text as="h1" size="xl" weight="bold">
                        Thư viện giao diện
                    </Text>
                    <Text tone="muted">
                        Thử biểu mẫu, phản hồi và bố cục trước khi đưa vào game.
                    </Text>
                </Stack>
                <Stack
                    as="nav"
                    gap="xs"
                    className="library-navigation"
                    aria-label="Nhóm component"
                >
                    {sections.map(({ id, label, icon: Icon }) => (
                        <Button asChild key={id} variant="ghost" size="sm">
                            <a href={`#${id}`}>
                                <Icon aria-hidden="true" />
                                {label}
                            </a>
                        </Button>
                    ))}
                </Stack>
                <Stack className="library-workspace" gap="lg">
                    <Grid breakpoint="lg" gap="md" ratio="wide-first">
                        <FormPreview {...options} />
                        <Stack gap="md">
                            <ButtonPreview />
                            <FeedbackPreview />
                            <ColorsPreview />
                        </Stack>
                    </Grid>
                    <LayoutPreview />
                </Stack>
            </Container>
        </>
    );
}

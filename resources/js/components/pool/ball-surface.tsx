import { useEffect, useRef } from 'react';
import type { Orientation } from './rolling';

const size = 40;
const ballPalette = [
    'ivory',
    'yellow',
    'blue',
    'red',
    'berry',
    'orange',
    'green',
    'brown',
    'hole',
];
type Rgb = [number, number, number];

function paletteColor(
    element: HTMLCanvasElement,
    name: string,
): Rgb | undefined {
    const css = getComputedStyle(element)
        .getPropertyValue(`--palette-pool-${name}`)
        .trim();
    if (!/^#[\da-f]{6}$/i.test(css)) return undefined;
    return [1, 3, 5].map((offset) =>
        parseInt(css.slice(offset, offset + 2), 16),
    ) as Rgb;
}

const materialPoints = Array.from({ length: size * size }, (_, index) => {
    const x = ((index % size) + 0.5) / (size / 2) - 1;
    const y = (Math.floor(index / size) + 0.5) / (size / 2) - 1;
    const length = Math.hypot(x, y);
    const z = Math.sqrt(Math.max(0, 1 - x * x - y * y));
    const light = Math.max(0, -0.34 * x - 0.475 * y + 0.812 * z);
    const highlight = Math.max(0, -0.32 * x - 0.43 * y + 0.846 * z) ** 37 * 170;
    return {
        x,
        y,
        z,
        light,
        highlight,
        alpha: Math.max(0, Math.min(255, (1 - length) * size * 160)),
    };
});

function labelMask(number: number) {
    const mask = document.createElement('canvas');
    mask.width = mask.height = size;
    const ctx = mask.getContext('2d');
    if (!ctx) return undefined;
    ctx.font = `bold ${number > 9 ? 22 : 26}px system-ui`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(String(number), size / 2, size / 2);
    return ctx.getImageData(0, 0, size, size).data;
}

export function BallSurface({
    number,
    orientation,
}: {
    number: number;
    orientation: Orientation;
}) {
    const canvas = useRef<HTMLCanvasElement>(null);
    const painter = useRef<{
        ctx: CanvasRenderingContext2D;
        image: ImageData;
        color: Rgb;
        ivory: Rgb;
        ink: Rgb;
        label?: Uint8ClampedArray;
    }>(null);

    useEffect(() => {
        const node = canvas.current;
        const ctx = node?.getContext('2d');
        if (!node || !ctx) return;
        const color = paletteColor(
            node,
            ballPalette[number > 8 ? number - 8 : number],
        );
        const ivory = paletteColor(node, 'ivory');
        const ink = paletteColor(node, 'ink');
        if (!color || !ivory || !ink) return;
        painter.current = {
            ctx,
            image: ctx.createImageData(size, size),
            color,
            ivory,
            ink,
            label: number ? labelMask(number) : undefined,
        };
        return () => {
            painter.current = null;
        };
    }, [number]);

    useEffect(() => {
        const paint = painter.current;
        if (!paint) return;
        const { ctx, image, color, ivory, ink, label } = paint;
        const [a, b, c, w] = orientation;
        const xx = 1 - 2 * (b * b + c * c);
        const xy = 2 * (a * b + c * w);
        const xz = 2 * (a * c - b * w);
        const yx = 2 * (a * b - c * w);
        const yy = 1 - 2 * (a * a + c * c);
        const yz = 2 * (b * c + a * w);
        const zx = 2 * (a * c + b * w);
        const zy = 2 * (b * c - a * w);
        const zz = 1 - 2 * (a * a + b * b);

        for (const [
            index,
            { x, y, z, light, highlight, alpha },
        ] of materialPoints.entries()) {
            const offset = index * 4;
            if (!alpha) continue;
            const u = x * xx + y * xy + z * xz;
            const v = x * yx + y * yy + z * yz;
            const depth = x * zx + y * zy + z * zz;
            const striped =
                number > 8 && Math.abs(v * 0.92 + depth * 0.39) > 0.43;
            const decal = number > 0 && Math.abs(depth) > 0.886;
            const base = decal || striped ? ivory : color;
            let lettering = 0;
            if (decal && label) {
                const col = Math.max(
                    0,
                    Math.min(
                        size - 1,
                        Math.floor(
                            size * (0.5 + (u / 0.94) * Math.sign(depth)),
                        ),
                    ),
                );
                const row = Math.max(
                    0,
                    Math.min(size - 1, Math.floor(size * (0.5 + v / 0.94))),
                );
                lettering = label[(row * size + col) * 4 + 3] / 255;
            }

            const chalk =
                number === 0
                    ? Math.max(
                          0,
                          1 - ((u - 0.26) ** 2 + (v + 0.22) ** 2) / 0.065,
                      ) * 0.11
                    : 0;
            const shade = (0.52 + 0.49 * light) * (1 - chalk);
            for (let channel = 0; channel < 3; channel++) {
                image.data[offset + channel] =
                    (base[channel] * (1 - lettering) +
                        ink[channel] * lettering) *
                        shade +
                    highlight;
            }
            image.data[offset + 3] = alpha;
        }

        ctx.putImageData(image, 0, 0);
        if (canvas.current) canvas.current.dataset.painted = 'true';
    }, [orientation]);

    return (
        <canvas
            ref={canvas}
            className="pool-ball-surface"
            width={size}
            height={size}
            aria-hidden="true"
        />
    );
}

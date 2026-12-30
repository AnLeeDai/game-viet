import type { Color, Piece } from '@/components/chess/types';

export const xiangqiColors: Record<Color, string> = { w: 'Đỏ', b: 'Đen' };

export const xiangqiPieces = {
    k: { name: 'Tướng', w: '帥', b: '將' },
    a: { name: 'Sĩ', w: '仕', b: '士' },
    e: { name: 'Tượng', w: '相', b: '象' },
    n: { name: 'Mã', w: '傌', b: '馬' },
    r: { name: 'Xe', w: '俥', b: '車' },
    c: { name: 'Pháo', w: '炮', b: '砲' },
    p: { name: 'Tốt', w: '兵', b: '卒' },
};

export function XiangqiPiece({ piece }: { piece: Piece }) {
    const color = piece[0] as Color;
    const kind = piece[1] as keyof typeof xiangqiPieces;

    return (
        <span className="xiangqi-piece" data-color={color} aria-hidden="true">
            {xiangqiPieces[kind][color]}
        </span>
    );
}

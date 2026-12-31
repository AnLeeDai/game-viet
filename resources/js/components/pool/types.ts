import type { Color, Room } from '@/components/chess/types';
import type { VietcoinPlayProps } from '@/components/vietcoin';

export type Ball = [number, number, number];
export type Point = [number, number];
export type ShotAim = { angle: number; power: number };
export type Mode = 'local' | 'computer' | 'online';
export type Group = 'solid' | 'stripe';
export type Foul = 'scratch' | 'miss' | 'wrongBall' | 'weakBreak' | 'noRail';

export type PoolGame = {
    id: string;
    mode: Mode;
    bot: { id: string; name: string } | null;
    playerColor: Color;
    turn: Color;
    balls: Ball[];
    groups: Record<Color, Group | null>;
    breaking: boolean;
    ballInHand: boolean;
    winner: Color | null;
    reason: 'eight' | 'earlyEight' | 'resigned' | null;
    version: number;
    last: { seat: Color; pocketed: number[]; foul: Foul | null } | null;
    status: 'playing' | 'finished';
    canShoot: boolean;
    computerTurn: boolean;
    placement: Point | null;
};

export type Motion = {
    version: number;
    interval: number;
    frames: Ball[][];
    duration?: number;
    sounds?: PoolSound[];
};

export type PoolReply = Partial<VietcoinPlayProps> & {
    game?: PoolGame | null;
    room?: Room;
    frames?: Motion[];
    message?: string;
    errors?: Record<string, string[]>;
};

export const foulNames: Record<Foul, string> = {
    scratch: 'Bi cái rơi xuống lỗ.',
    miss: 'Bi cái chưa chạm bi mục tiêu.',
    wrongBall: 'Bi cái chạm sai nhóm bi trước.',
    weakBreak: 'Cú phá phải vào bi hoặc đưa ít nhất 4 bi mục tiêu chạm băng.',
    noRail: 'Sau khi chạm bi, cần có bi vào lỗ hoặc chạm băng.',
};

export type PoolSound = [
    time: number,
    kind: 'cue' | 'contact' | 'cushion' | 'pocket',
    x: number,
    y: number,
    strength: number,
    number: number,
];

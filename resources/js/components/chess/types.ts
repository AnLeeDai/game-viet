export type Color = 'w' | 'b';
export type PieceKind = 'k' | 'q' | 'r' | 'b' | 'n' | 'p';
type BoardPieceKind = PieceKind | 'a' | 'e' | 'c';
export type Piece = `${Color}${BoardPieceKind}`;
export type BoardVariant = 'chess' | 'xiangqi';
export type Promotion = 'q' | 'r' | 'b' | 'n';
export type Mode = 'computer' | 'local';
export type RoomStatus =
    | 'waiting'
    | 'ready'
    | 'playing'
    | 'finished'
    | 'closed';
export type RematchAction = 'offer' | 'accept' | 'decline' | 'cancel';

export type Room = {
    code: string;
    name: string;
    public: boolean;
    stake: number;
    status: RoomStatus;
    href: string;
    rematch: {
        id: string;
        by: Color;
        status: 'pending' | 'declined';
        stake?: number;
    } | null;
    rematchRevision: string;
    ready: Record<Color, boolean>;
    waitingUntil: string | null;
    timedOut: boolean;
};

export type Selection = {
    from: string;
    to: string;
    promotion: Promotion | null;
    preview?: {
        pieces: Record<string, Piece | null>;
        turn: Color;
        captured: Piece | null;
        rook: { from: string; to: string } | null;
    };
};

export type Move = Selection & {
    captured: Piece | null;
    rook: { from: string; to: string } | null;
};

export type Frame = {
    ply: number;
    pieces: Record<string, Piece | undefined>;
    turn: Color;
    check: string | null;
    lastMove: Move | null;
};

export type Game = Frame & {
    id: string;
    mode: Mode | 'online';
    bot: { id: string; name: string } | null;
    playerColor: Color;
    version: number;
    status:
        | 'playing'
        | 'checkmate'
        | 'stalemate'
        | 'material'
        | 'fifty_move'
        | 'repetition'
        | 'perpetual_check'
        | 'resigned';
    winner: Color | null;
    legalMoves: Selection[];
};

export const pieceNames: Record<PieceKind, string> = {
    k: 'Vua',
    q: 'Hậu',
    r: 'Xe',
    b: 'Tượng',
    n: 'Mã',
    p: 'Tốt',
};

export const colorNames: Record<Color, string> = { w: 'Trắng', b: 'Đen' };

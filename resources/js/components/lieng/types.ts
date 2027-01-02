export type Move = 'check' | 'call' | 'raise' | 'fold' | 'all-in';
export type Seat = {
    name: string;
    bot: boolean;
    botId: string | null;
    paid: number;
    bet?: number;
    awarded: number;
    returned: number;
    folded: boolean;
    allIn: boolean;
    action: Move | null;
    cards: number[] | null;
    rank: string | null;
};

export type PhomAction = 'draw' | 'take' | 'discard';
export type LiengGame = {
    poker?: {
        board: number[];
        small: number;
        big: number;
        blind: number;
        remaining: number | null;
        price: number;
        winners: number[];
        street: string;
    };
    phom?: {
        rounds: number;
        stock: number;
        groups: number[][];
        picked: number | null;
        top: number | null;
        from: number | null;
        action: PhomAction | null;
        canDraw: boolean;
        canTake: boolean;
        takeUnits: number | null;
        discardable: number[];
        u: boolean;
        liable: number | null;
        details: {
            taken: number[];
            discards: number[];
            count: number;
            place: number | null;
            melds: number[][];
            dead: number[];
        }[];
        payments: {
            from: number;
            to: number;
            reason: string;
            amount: number;
            due?: number;
        }[];
    };
    id: string;
    mode: 'computer' | 'online';
    stake: number;
    seats: Seat[];
    turn: number;
    dealer: number;
    viewer: number | null;
    version: number;
    winner: number | null;
    result: { net: number; outcome: 'win' | 'loss' | 'draw' } | null;
    showdown: boolean;
    computerTurn: boolean;
    deadline: number | null;
    turnSeconds: number;
    serverTime: number;
    lastMove: { seat: number; action: Move } | null;
    pot: number;
    toCall: number;
    nextAt: number | null;
    actions: Partial<Record<Move, number>>;
};

export type LiengRoom = {
    phom?: boolean;
    poker?: boolean;
    revision: string | null;
    code: string;
    name: string;
    stake: number;
    status: 'waiting' | 'ready' | 'playing' | 'finished' | 'closed';
    occupied: number;
    capacity: number;
    href: string;
    waitingUntil: number | null;
    serverTime: number;
    bots: number;
    botSeats: { botId: string; name: string }[];
    running: boolean;
    paused: boolean;
    dealAfter: number | null;
    nextAt: number | null;
    notice: string | null;
    proposal: {
        id: string;
        stake: number;
        endsAt: number;
        yes: number;
        no: number;
        total: number;
        mine: boolean | null;
    } | null;
    requests: { id: number; name: string; stake: number }[];
    requestedStake: number | null;
    funding: {
        required: number;
        missing: number;
        hasShortage: boolean;
        affected: {
            id: number;
            name: string;
            amount: number;
            waitingForReply: boolean;
        }[];
        offer: { id: string; amount: number; lenderName: string } | null;
        lenders: { id: number; name: string }[];
        requestedFrom: string | null;
        requestedAmount: number | null;
        resumeLoan: string | null;
        awaitingResume: boolean;
        requests: {
            id: string;
            borrowerId: number;
            name: string;
            amount: number;
        }[];
    };
    members: { id: number; name: string; ready: boolean }[];
};

export const moveNames: Record<Move, string> = {
    check: 'Xem',
    call: 'Theo',
    raise: 'Tố',
    fold: 'Úp bài',
    'all-in': 'Tất tay',
};

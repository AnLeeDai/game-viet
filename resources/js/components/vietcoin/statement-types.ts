export type Party = {
    name: string;
    userId: number | null;
    accountNumber: string | null;
    botId?: string;
};

export type StatementEntry = {
    id: number;
    reference: string;
    kind: string;
    game: 'chess' | 'pool' | 'xiangqi' | 'lieng' | 'phom' | 'poker' | null;
    matchId: string | null;
    delta: number;
    balanceAfter: number;
    date: string | null;
    from: Party;
    to: Party;
    opponent: Party | null;
    winner: Party | null;
    wagerStatus: string | null;
    note: string | null;
    legacyPayout: boolean;
};

export type StatementPage = {
    direction: 'all' | 'in' | 'out';
    next: string | null;
    previous: string | null;
};

export function formatAccount(account: string) {
    return account.replace(/(\d{4})(?=\d)/g, '$1 ');
}

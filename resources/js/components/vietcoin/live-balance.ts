import { router } from '@inertiajs/react';

export const balanceEvent = 'vietcoin:balance';

export function updateVietcoinBalance(balance: number | null) {
    window.dispatchEvent(new CustomEvent(balanceEvent, { detail: balance }));
    router.replaceProp('vietcoinBalance', balance);
}

import { Check, X } from 'lucide-react';
import { Button, Stack, Text } from '@/components';
import { coinAmount } from '@/components/vietcoin';
import type { LiengRoom } from './types';
import { useSecondsUntil } from './use-turn-clock';

export function LiengStakeVote({
    proposal,
    reserveMultiplier = 1,
    serverTime,
    busy,
    onVote,
}: {
    reserveMultiplier?: number;
    proposal: NonNullable<LiengRoom['proposal']>;
    serverTime: number;
    busy: boolean;
    onVote: (id: string, agree: boolean) => void;
}) {
    const voteSeconds = useSecondsUntil(proposal.endsAt, serverTime);
    return (
        <section className="lieng-ballot" aria-label="Biểu quyết mức cọc">
            <Stack gap="xs">
                <Text weight="bold">
                    Tăng cọc lên {coinAmount(proposal.stake)}
                </Text>
                {reserveMultiplier > 1 && (
                    <Text size="sm">
                        Mỗi ghế giữ trước{' '}
                        {coinAmount(proposal.stake * reserveMultiplier)}.
                    </Text>
                )}
                <Text size="sm">Áp dụng từ ván sau nếu quá nửa đồng ý.</Text>
                <Text size="sm" tone="muted">
                    Đồng ý {proposal.yes} · Từ chối {proposal.no} · Chưa trả lời{' '}
                    {proposal.total - proposal.yes - proposal.no}
                </Text>
                <Text size="sm" role="timer">
                    Còn {voteSeconds ?? '…'} giây. Hết giờ, phiếu trống tính là
                    đồng ý.
                </Text>
                <Stack direction="row" gap="xs">
                    <Button
                        icon={Check}
                        size="sm"
                        variant={proposal.mine === true ? 'primary' : 'outline'}
                        aria-pressed={proposal.mine === true}
                        disabled={busy || voteSeconds === 0}
                        onClick={() => onVote(proposal.id, true)}
                    >
                        Đồng ý
                    </Button>
                    <Button
                        icon={X}
                        size="sm"
                        variant={
                            proposal.mine === false ? 'primary' : 'outline'
                        }
                        aria-pressed={proposal.mine === false}
                        disabled={busy || voteSeconds === 0}
                        onClick={() => onVote(proposal.id, false)}
                    >
                        Từ chối
                    </Button>
                </Stack>
            </Stack>
        </section>
    );
}

<?php

namespace App\Arcade;

use App\Models\LiengWager;
use App\Models\User;
use App\Models\VietcoinAccount;
use App\Models\VietcoinEntry;
use App\Models\VietcoinTransfer;
use App\Models\VietcoinWager;
use Illuminate\Support\Str;

/** @phpstan-type Party array{name: string, userId: ?int, accountNumber: ?string, botId?: string} */
final class VietcoinStatement
{
    private const GAME_VIET = ['name' => 'Game Việt', 'userId' => null, 'accountNumber' => null];

    private const TABLE = ['name' => 'Quỹ cược', 'userId' => null, 'accountNumber' => null];

    private const LEGACY_PAYOUT = ['name' => 'Quyết toán cũ', 'userId' => null, 'accountNumber' => null];

    /**
     * @return array{
     *     entries: list<array{id: int, reference: string, kind: string, game: ?string, matchId: ?string, delta: int, balanceAfter: int,
     *         date: ?string, from: Party, to: Party, opponent: ?Party, winner: ?Party, wagerStatus: ?string, note: ?string, legacyPayout: bool}>,
     *     statement: array{direction: string, next: ?string, previous: ?string}
     * }
     */
    public function page(User $user, string $account, string $direction): array
    {
        $query = VietcoinEntry::query()->where('user_id', $user->id)->with('transfer')->latest('id');
        match ($direction) {
            'in' => $query->where('delta', '>', 0),
            'out' => $query->where('delta', '<', 0),
            default => $query,
        };
        $page = $query->cursorPaginate(20)->appends(['direction' => $direction]);
        $matchIds = collect($page->items())
            ->map(fn (VietcoinEntry $entry) => $this->matchId($entry))->filter()->unique()->all();
        $wagers = VietcoinWager::query()->whereKey($matchIds)->get()->keyBy('id');
        $liengWagers = LiengWager::query()->where('user_id', $user->id)->whereIn('match_id', $matchIds)->get()->keyBy('match_id');
        $opponentIds = $wagers->toBase()->map(fn (VietcoinWager $wager) => $this->opponentId($wager, $user->id))
            ->merge($liengWagers->pluck('winner_id'))->filter()->unique()->all();
        $names = User::query()->whereKey($opponentIds)->pluck('name', 'id');
        $accounts = VietcoinAccount::query()->whereIn('user_id', $opponentIds)->pluck('number', 'user_id');
        $owner = self::party($user->name, $user->id, $account);
        $entries = [];

        foreach ($page->items() as $entry) {
            $transfer = $entry->transfer;
            $matchId = $this->matchId($entry);
            $wager = $matchId === null ? null : $wagers->get($matchId);
            $lieng = $matchId === null ? null : $liengWagers->get($matchId);
            $opponentId = $wager === null ? null : $this->opponentId($wager, $user->id);
            $againstBot = $wager?->expires_at !== null && $wager->second_user_id === $opponentId;
            $opponent = $opponentId === null ? null : self::party(
                $againstBot ? GameBots::label($wager->game, $wager->bot_id) : ($names->get($opponentId) ?? 'Tài khoản đã đóng'),
                $opponentId,
                $accounts->get($opponentId),
                $againstBot ? $wager->bot_id : null,
            );
            if ($wager?->bot_funded && $wager->bot_id !== null && $wager->first_user_id === $user->id) {
                $opponent = self::party(GameBots::label($wager->game, $wager->bot_id), null, null, $wager->bot_id);
            }
            $liengWinner = $lieng?->winner_id;
            $botNote = str_starts_with($entry->event_key, 'phom:') ? (explode(':', $entry->event_key)[3] ?? null) : null;
            if (in_array($entry->kind, ['bot_grant', 'bot_return', 'bot_profit'], true)) {
                $botNote = 'Bot kế toán · '.($entry->counterparty['botId'] ?? '').' · '.$matchId;
                $opponent = null;
                $wager = null;
            } elseif ($wager?->bot_id !== null && $wager->second_user_id === $user->id) {
                $botNote = GameBots::label($wager->game, $wager->bot_id)." ({$wager->bot_id})";
            } elseif ($entry->kind === 'hold' && $lieng?->bot_count > 0) {
                $bots = array_map(fn (string $id): string => GameBots::ROSTERS[$lieng->game][$id] ?? $id, $lieng->bot_ids ?? []);
                $botNote = "Giữ vốn cho {$lieng->bot_count} máy ".($lieng->game === 'phom' ? 'Phỏm' : 'Liêng').($bots ? ' ('.implode(', ', $bots).')' : '').'. Phần chưa cược được hoàn khi ván kết thúc.';
            }
            $legacyPayout = $entry->kind === 'win' && $entry->counterparty === null;
            $counterparty = $entry->counterparty ?? match ($entry->kind) {
                'stake_return', 'refund', 'hold' => self::TABLE,
                'win' => self::LEGACY_PAYOUT,
                default => self::GAME_VIET,
            };
            $entries[] = [
                'id' => $entry->id,
                'reference' => $transfer === null ? 'VC-'.str_pad((string) $entry->id, 8, '0', STR_PAD_LEFT) : self::transferReference($transfer),
                'kind' => $entry->kind,
                'game' => $entry->game,
                'matchId' => $matchId,
                'delta' => $entry->delta,
                'balanceAfter' => $entry->balance_after,
                'date' => $entry->created_at?->toIso8601String(),
                'from' => $transfer === null
                    ? ($entry->delta > 0 ? $counterparty : $owner)
                    : self::party($transfer->sender_name, $transfer->sender_id, $transfer->sender_account),
                'to' => $transfer === null
                    ? ($entry->delta > 0 ? $owner : $counterparty)
                    : self::party($transfer->recipient_name, $transfer->recipient_id, $transfer->recipient_account),
                'opponent' => $opponent,
                'winner' => $wager?->bot_funded && $wager->status === 'lost' ? $opponent : ($lieng?->winner_bot_id !== null
                    ? self::party(GameBots::label($lieng->game, $lieng->winner_bot_id), $liengWinner, $accounts->get($liengWinner), $lieng->winner_bot_id)
                    : match ($wager->winner_id ?? ($entry->kind === 'hold' ? null : $liengWinner)) {
                        $user->id => $owner,
                        null => null,
                        $opponentId => $opponent,
                        default => $liengWinner === null ? null : self::party(
                            $names->get($liengWinner) ?? 'Tài khoản đã đóng', $liengWinner, $accounts->get($liengWinner),
                        ),
                    }),
                'wagerStatus' => $wager->status ?? $lieng?->status,
                'legacyPayout' => $legacyPayout,
                'note' => $transfer->note ?? $botNote ?? ($legacyPayout ? 'Bút toán trước đây lưu tổng tiền trả cho ván.' : null),
            ];
        }

        return [
            'entries' => $entries,
            'statement' => [
                'direction' => $direction,
                'next' => $page->nextPageUrl(),
                'previous' => $page->previousPageUrl(),
            ],
        ];
    }

    public static function transferReference(VietcoinTransfer $transfer): string
    {
        return 'VC-'.strtoupper($transfer->id);
    }

    /** @return Party */
    public static function party(string $name, ?int $id, ?string $account, ?string $botId = null): array
    {
        $party = ['name' => $name, 'userId' => $id, 'accountNumber' => $account];
        if ($botId !== null) {
            $party['botId'] = $botId;
        }

        return $party;
    }

    private function matchId(VietcoinEntry $entry): ?string
    {
        if (! in_array($entry->kind, ['hold', 'phom_loss', 'win', 'refund', 'stake_return', 'guest_win', 'guest_reward', 'bot_grant', 'bot_return', 'bot_profit'], true)) {
            return null;
        }
        $matchId = explode(':', $entry->event_key)[1] ?? '';

        return Str::isUuid($matchId) ? $matchId : null;
    }

    private function opponentId(VietcoinWager $wager, int $userId): ?int
    {
        return match ($userId) {
            $wager->first_user_id => $wager->second_user_id,
            $wager->second_user_id => $wager->first_user_id,
            default => null,
        };
    }
}

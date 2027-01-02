<?php

namespace App\Lieng;

use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Models\LiengRoom;
use App\Models\User;
use App\Phom\Hand as PhomHand;
use App\Poker\Hand as PokerHand;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Rooms
{
    public const VOTE_SECONDS = 20;

    public function __construct(private readonly Vietcoin $wallet, private readonly Loans $loans) {}

    public function saveHand(LiengRoom $room, Hand|PhomHand|PokerHand $hand): void
    {
        if ($hand->nextAt() !== null) {
            $this->wallet->finishLieng($hand);
        } else {
            $this->wallet->syncPhom($hand);
        }
        $room->hand = $hand->store();
        $room->save();
    }

    public function removeRoom(LiengRoom $room): void
    {
        $hand = $room->match();
        if ($hand !== null && $hand->nextAt() === null) {
            // A fully disconnected human-only table has no winner. Refund it.
            $mustSettle = match (true) {
                $hand instanceof PhomHand => $hand->botReserve() > 0,
                $hand instanceof PokerHand => $hand->hasHumanAllIn() || array_any($hand->store()['seats'], fn ($seat) => $seat['bot'] && ! $seat['folded']),
                default => $hand->hasHumanAllIn(),
            };
            if ($hand->usesWallet() && $mustSettle) {
                if ($hand instanceof PhomHand) {
                    foreach ($hand->store()['seats'] as $i => $seat) {
                        if (! $seat['bot']) {
                            $hand->leave($i);
                        }
                    }
                }
                $hand->finishDepartedTable();
                $this->wallet->finishLieng($hand);
            } else {
                $this->wallet->settleLieng($hand->store()['id']);
            }
        }
        if ($hand?->usesWallet()) {
            VietcoinAccountant::collectBots($hand->store()['id']);
        }
        $this->loans->cancelOffers($room);
        $room->delete();
    }

    /** @return array<int, int> */
    public function shortages(LiengRoom $room, bool $lock = false): array
    {
        if (! $room->acceptsFunding()) {
            return [];
        }
        $ids = array_column($room->members, 'id');
        $query = User::query()->whereKey($ids)->orderBy('id');
        $wallets = ($lock ? $query->lockForUpdate() : $query)->get()->keyBy('id');
        $required = $room->requiredBalance();
        $shortages = [];
        foreach ($ids as $id) {
            $wallet = $wallets->get($id);
            $missing = $required - ($wallet === null ? 0 : $this->wallet->available($wallet, lockDebt: $lock));
            if ($missing > 0) {
                $shortages[$id] = $missing;
            }
        }

        return $shortages;
    }

    public function deal(LiengRoom $room): bool
    {
        if ($room->awaitingResume()) {
            return false;
        }
        $settings = $room->settings();
        $players = array_map(fn (array $seat): array => [
            'id' => $seat['id'], 'name' => $seat['name'], 'bot' => false,
        ], $room->members);
        $ids = array_column($players, 'id');
        $players = [...$players, ...VietcoinAccountant::cardSeats($settings['bots'], $room->game ?? 'lieng', $room->stake, $room->hand['id'] ?? null, array_column($room->hand['seats'] ?? [], 'botId'))];
        $dealer = random_int(0, count($players) - 1);
        $previous = $room->match();
        $hand = match ($room->game) {
            'poker' => PokerHand::deal($players, 'online', $room->stake,
                $previous instanceof PokerHand ? ($previous->store()['dealer'] + 1) % count($players) : $dealer,
                $previous instanceof PokerHand ? $previous : null),
            'phom' => PhomHand::deal($players, 'online', $room->stake, $dealer),
            default => Hand::deal($players, 'online', $room->stake, $dealer, $previous instanceof Hand ? $previous : null),
        };
        if (! $this->wallet->holdLieng($hand, $ids, $room->id, $room->hand['id'] ?? null)) {
            return false;
        }
        $this->loans->cancelOffers($room);
        $settings['running'] = true;
        $settings['paused'] = false;
        $settings['dealAfter'] = 0;
        $settings['notice'] = null;
        $room->table_settings = $settings;
        $room->waiting_until = null;
        $this->saveHand($room, $hand);

        return true;
    }

    public function propose(LiengRoom $room, int $stake): void
    {
        $settings = $room->settings();
        if ($settings['proposal'] !== null) {
            throw ValidationException::withMessages(['stake' => 'Bàn đang biểu quyết mức cọc khác.']);
        }
        if ($stake === $room->stake) {
            throw ValidationException::withMessages(['stake' => 'Chọn mức cọc khác mức hiện tại.']);
        }
        $settings['requests'] = [];
        if ($stake < $room->stake || count($room->members) === 1) {
            $this->loans->cancelOffers($room);
            $room->stake = $stake;
            $settings['paused'] = false;
            $settings['notice'] = 'Đã chốt mức cọc cho ván tiếp theo.';
        } else {
            $votes = array_fill_keys(array_column($room->members, 'id'), null);
            $votes[$room->members[0]['id']] = true;
            $settings['proposal'] = [
                'id' => (string) Str::uuid(), 'stake' => $stake,
                'endsAt' => now()->getTimestamp() + self::VOTE_SECONDS, 'votes' => $votes,
            ];
            $settings['notice'] = null;
        }
        $room->table_settings = $settings;
        $room->save();
    }

    public function resolveVote(LiengRoom $room): void
    {
        $settings = $room->settings();
        $proposal = $settings['proposal'];
        if ($proposal === null) {
            return;
        }
        $votes = array_intersect_key($proposal['votes'], array_flip(array_column($room->members, 'id')));
        $expired = now()->getTimestamp() >= $proposal['endsAt'];
        if (! $expired && in_array(null, $votes, true)) {
            return;
        }
        $yes = count(array_filter($votes, fn (?bool $vote): bool => $vote === true || ($vote === null && $expired)));
        $approved = 2 * $yes > count($votes);
        if ($approved) {
            $this->loans->cancelOffers($room);
            $room->stake = $proposal['stake'];
            $settings['paused'] = false;
            $settings['dealAfter'] = now()->getTimestamp() + Hand::BETWEEN_SECONDS;
        }
        $settings['proposal'] = null;
        $settings['notice'] = $approved
            ? 'Biểu quyết thông qua mức cọc mới.'
            : 'Biểu quyết không đủ số phiếu đồng ý. Giữ mức cọc hiện tại.';
        $room->table_settings = $settings;
        $room->save();
    }

    // The caller locks the room before changing membership or the hand.
    public function tick(LiengRoom $room, bool $autoDeal = true): bool
    {
        $cutoff = now()->getTimestamp() - LiengRoom::PRESENCE_SECONDS;
        $before = $room->members;
        $room->members = array_values(array_filter($before, fn (array $member): bool => $member['seen'] > $cutoff));
        if ($room->members === [] || $room->waiting_until?->lt(now()->subMinutes(5)) === true) {
            $this->removeRoom($room);

            return false;
        }

        $hand = $room->match();
        $left = array_diff(array_column($before, 'id'), array_column($room->members, 'id'));
        if ($left && $hand?->usesWallet()) {
            VietcoinAccountant::collectBots($hand->store()['id']);
        }
        foreach ($left as $id) {
            $this->loans->cancelOffers($room, $id);
        }
        if ($hand !== null) {
            if ($room->table_settings === null && $hand->store()['winner'] === null) {
                $room->table_settings = array_replace($room->settings(), ['running' => true]);
            }
            foreach ($left as $id) {
                if (($seat = $hand->viewersSeat($id)) !== null) {
                    $hand->leave($seat);
                }
            }
            $hand->tick($hand->botDue() ? $this->wallet->liengBalances($hand, lock: true) : []);
            if ($hand->store() !== $room->hand) {
                $this->saveHand($room, $hand);
            }
        }
        if ($room->isDirty(['members', 'table_settings'])) {
            $room->save();
        }
        $this->resolveVote($room);
        $settings = $room->settings();
        $now = now()->getTimestamp();
        if ($settings['paused'] && $now >= $settings['dealAfter'] && $this->shortages($room) === []) {
            $settings['paused'] = false;
            $room->table_settings = $settings;
            $room->save();
        }
        $nextAt = $hand?->nextAt();
        if ($autoDeal && ! $room->awaitingResume() && $settings['running'] && ! $settings['paused'] && $settings['proposal'] === null
            && $room->occupied() >= 2 && $nextAt !== null
            && $now >= max($nextAt, $settings['dealAfter'])
            && array_filter($room->members, fn (array $member): bool => $member['seen'] <= $now - Hand::BETWEEN_SECONDS) === []) {
            try {
                if (DB::transaction(fn () => $this->deal($room))) {
                    return true;
                }
            } catch (ValidationException $error) {
                $settings['notice'] = $error->errors()['stake'][0] ?? 'Không thể chia ván mới.';
                $settings['dealAfter'] = $now + Hand::BETWEEN_SECONDS;
            }
            $settings['paused'] = true;
            $room->table_settings = $settings;
            $room->save();
        }

        return true;
    }

    public function prune(): void
    {
        LiengRoom::query()->select('id')->chunkById(50, function (Collection $rooms): void {
            foreach ($rooms as $row) {
                DB::transaction(function () use ($row): void {
                    $room = LiengRoom::query()->lockForUpdate()->find($row->id);
                    if ($room !== null) {
                        $this->tick($room);
                    }
                }, 3);
            }
        });
    }
}

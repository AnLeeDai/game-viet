<?php

namespace App\Lieng;

use App\Arcade\BotPerformance;
use App\Arcade\VietcoinAccountant;
use App\Phom\Hand as PhomHand;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-import-type State from PhomHand as PhomState
 *
 * @phpstan-type Player array{id: ?int, name: string, bot: bool, botId?: string}
 * @phpstan-type Seat array{id: ?int, name: string, bot: bool, botId?: string, cards: array{int, int, int}, paid: int, folded: bool, acted: bool, action: ?string, allIn?: bool, stack?: int, shoved?: bool, shoveRate?: float}
 * @phpstan-type State array{id: string, mode: string, stake: int, seats: list<Seat>, turn: int, dealer: int, price: int, version: int, winner: ?int, showdown: bool, deadline: ?int, cap?: int, walletBetting?: bool, nextAt?: int, botAt?: int, lastMove?: array{seat: int, action: string}}
 */
final class Hand
{
    public const MAX_SEATS = 6;

    // Only pre-wallet hands have a shared, fixed stack.
    private const LEGACY_STACK_MULTIPLIER = 3;

    public const TURN_SECONDS = 20;

    public const BETWEEN_SECONDS = 8;

    private const PRACTICE_STACK = 100;

    /** @param State|PhomState $state */
    public static function restore(array $state): self|PhomHand
    {
        return isset($state['game']) ? new PhomHand($state) : new self($state);
    }

    /** @param State $state */
    public function __construct(private array $state)
    {
        if (! isset($state['cap'])) {
            $ante = max(1, $state['stake']);
            $this->state['cap'] = self::LEGACY_STACK_MULTIPLIER * $ante;
            $this->state['price'] *= $ante;
            foreach ($this->state['seats'] as &$seat) {
                $seat['paid'] *= $ante;
            }
            unset($seat);
        }
    }

    /** @param Player $player */
    private static function seatKey(array $player): string
    {
        return $player['bot'] ? 'bot:'.($player['botId'] ?? '') : 'user:'.($player['id'] ?? 'guest');
    }

    /**
     * One decaying public statistic per returning player, never cards or results.
     * Update only on a redeal, so a reconnect or a repeated move cannot count twice.
     *
     * @return array<string,float>
     */
    private function shoveRates(): array
    {
        $rates = [];
        foreach ($this->state['seats'] as $seat) {
            $rate = $seat['shoveRate'] ?? Computer::INITIAL_SHOVE_RATE;
            $shoved = $seat['shoved'] ?? false;
            // Forced antes and calls with the last chips are not voluntary raises.
            if ($this->state['winner'] !== null && $seat['action'] !== null && ($shoved || $seat['action'] !== 'all-in')) {
                $rate = 0.75 * $rate + ($shoved ? 0.25 : 0);
            }
            $rates[self::seatKey($seat)] = $rate;
        }

        return $rates;
    }

    /** @param list<Player> $players */
    public static function deal(array $players, string $mode, int $stake, int $dealer, ?self $previous = null): self
    {
        $rates = $previous !== null && $previous->state['mode'] === $mode && $previous->state['stake'] === $stake
            ? $previous->shoveRates() : [];
        $deck = Cards::deck();
        $ante = max(1, $stake);
        $seats = [];
        foreach ($players as $index => $player) {
            $seats[] = $player + [
                'cards' => [$deck[$index], $deck[$index + count($players)], $deck[$index + 2 * count($players)]],
                'paid' => $ante, 'folded' => false, 'acted' => false, 'action' => null,
                'shoveRate' => $rates[self::seatKey($player)] ?? Computer::INITIAL_SHOVE_RATE,
            ];
        }

        $hand = new self([
            'id' => (string) Str::uuid(), 'mode' => $mode, 'stake' => $stake, 'seats' => $seats,
            'turn' => $dealer, 'dealer' => $dealer, 'price' => $ante, 'version' => 0, 'winner' => null,
            'showdown' => false, 'deadline' => null, 'cap' => $stake > 0 ? VietcoinAccountant::TABLE_STAKES * $stake : self::PRACTICE_STACK,
            'walletBetting' => $stake > 0,
        ]);
        $hand->startClock();

        return $hand;
    }

    public function usesWallet(): bool
    {
        return $this->state['walletBetting'] ?? false;
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string,int>  $stacks
     */
    public function startWalletTurns(array $ids, array $stacks = []): void
    {
        foreach ($this->state['seats'] as $index => $seat) {
            if ($seat['bot'] && ($stacks || $this->usesWallet())) {
                $stack = $stacks[$seat['botId'] ?? ''] ?? 0;
                if ($stack < $seat['paid']) {
                    throw new \LogicException('Unfunded bot ante.');
                }
                $this->state['seats'][$index]['stack'] = $stack;
                if ($stack === $seat['paid']) {
                    $this->state['seats'][$index]['action'] = 'all-in';
                }
            }
        }
        foreach ($ids as $id) {
            $seat = $this->viewersSeat($id);
            if ($seat !== null && isset($this->state['seats'][$seat])) {
                $player = $this->state['seats'][$seat];
                $player['allIn'] = true;
                $player['action'] = 'all-in';
                $this->state['seats'][$seat] = $player;
            }
        }
        if (! $this->finishIfPossible() && $this->allIn($this->state['seats'][$this->state['turn']])) {
            $this->advanceTurn();
        }
    }

    /** @param Seat $seat */
    private function allIn(array $seat): bool
    {
        if ($seat['allIn'] ?? false) {
            return true;
        }

        if ($seat['bot']) {
            // Existing hands without per-seat escrow retain their original limit.
            return $seat['paid'] >= ($seat['stack'] ?? $this->cap());
        }

        return ! $this->usesWallet() && $seat['paid'] >= $this->cap();
    }

    /** @return State */
    public function store(): array
    {
        return $this->state;
    }

    public function viewersSeat(int $id): ?int
    {
        foreach ($this->state['seats'] as $index => $seat) {
            if ($seat['id'] === $id) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  array<int, int>  $balances  Available Vietcoin by user ID.
     * @return array<string, int>
     */
    public function actions(array $balances = []): array
    {
        if ($this->state['winner'] !== null) {
            return [];
        }
        $current = $this->state['seats'][$this->state['turn']];
        if ($this->allIn($current)) {
            return [];
        }
        $remaining = $this->remaining($current, $balances);
        $due = $this->state['price'] - $current['paid'];
        $actions = [$due > 0 ? 'call' : 'check' => min($due, $remaining), 'fold' => 0];
        $otherBettor = false;
        foreach ($this->state['seats'] as $index => $opponent) {
            if ($index !== $this->state['turn'] && ! $opponent['folded'] && $this->remaining($opponent, $balances) > 0) {
                $otherBettor = true;
                break;
            }
        }
        if ($remaining > $due && $otherBettor) {
            $actions['raise'] = $due + 1;
            $actions['all-in'] = $remaining;
        } elseif ($due > 0 && $remaining <= $due) {
            $actions['all-in'] = $remaining;
        }

        return $actions;
    }

    /**
     * @param  Seat  $seat
     * @param  array<int, int>  $balances
     */
    private function remaining(array $seat, array $balances): int
    {
        if ($this->allIn($seat)) {
            return 0;
        }

        $left = max(0, ($seat['stack'] ?? $this->cap()) - $seat['paid']);
        if (! $this->usesWallet() || $seat['bot']) {
            return $left;
        }

        return max(0, $balances[$seat['id']] ?? 0);
    }

    /** @param array<int, int> $balances */
    public function play(int $seat, string $action, ?int $amount = null, array $balances = []): void
    {
        $current = $this->state['seats'][$seat] ?? null;
        $actions = $action === 'fold' ? ['fold' => 0] : $this->actions($balances);
        if ($current === null || $current['folded'] || $this->state['winner'] !== null
            || $this->allIn($current) || $seat !== $this->state['turn'] || ! array_key_exists($action, $actions)) {
            throw ValidationException::withMessages(['action' => 'Thao tác này không hợp lệ ở lượt hiện tại.']);
        }

        if ($action === 'all-in' && $amount !== null && $amount !== $actions['all-in']) {
            throw ValidationException::withMessages(['amount' => 'Số dư tất tay đã đổi. Hãy xác nhận lại.']);
        }
        if ($action === 'call' && $amount !== null && $amount !== $actions['call']) {
            throw ValidationException::withMessages(['amount' => 'Số tiền theo đã đổi. Hãy xác nhận lại.']);
        }
        $confirmed = $amount !== null;
        $amount = $action === 'raise' ? ($amount ?? min($actions['all-in'], $actions['raise'] - 1 + max(1, $this->state['stake']))) : $actions[$action];
        if ($amount < $actions[$action] || ($action === 'raise' && $amount > $actions['all-in'])) {
            throw ValidationException::withMessages(['amount' => 'Số Vietcoin tố nằm ngoài giới hạn của lượt này.']);
        }
        $usesAllFunds = $this->usesWallet() && ! $current['bot'] && in_array($action, ['raise', 'call', 'all-in'], true)
            && ($balances[$current['id']] ?? 0) === $amount;
        if ($usesAllFunds && ! $confirmed) {
            throw ValidationException::withMessages(['amount' => 'Hãy xác nhận số Vietcoin tất tay.']);
        }

        $current['paid'] += $amount;
        $raised = $current['paid'] > $this->state['price'];
        if ($raised) {
            $this->state['price'] = $current['paid'];
            foreach ($this->state['seats'] as &$player) {
                $player['acted'] = false;
            }
            unset($player);
        }
        $current['acted'] = true;
        $current['allIn'] = $action === 'all-in' || $usesAllFunds;
        $current['action'] = $this->allIn($current) ? 'all-in' : $action;
        $current['shoved'] = $raised && $current['action'] === 'all-in';
        $current['folded'] = $action === 'fold';
        $this->state['seats'][$seat] = $current;
        $this->state['lastMove'] = ['seat' => $seat, 'action' => $current['action']];
        $this->advance();
    }

    public function leave(int $seat): void
    {
        if ($this->state['winner'] !== null || $this->state['seats'][$seat]['folded'] || $this->allIn($this->state['seats'][$seat])) {
            return;
        }
        if ($seat === $this->state['turn']) {
            $this->play($seat, 'fold');

            return;
        }
        $this->state['seats'][$seat]['folded'] = true;
        $this->state['seats'][$seat]['action'] = 'fold';
        $this->state['lastMove'] = ['seat' => $seat, 'action' => 'fold'];
        $this->state['version']++;
        $this->finishIfPossible();
    }

    public function expireTurn(): bool
    {
        if ($this->state['deadline'] === null || $this->state['deadline'] > now()->getTimestamp()) {
            return false;
        }
        $turn = $this->state['turn'];
        $this->play($turn, $this->state['seats'][$turn]['paid'] === $this->state['price'] ? 'check' : 'fold');

        return true;
    }

    private function advance(): void
    {
        $this->state['version']++;
        if ($this->finishIfPossible()) {
            return;
        }
        $this->advanceTurn();
    }

    private function advanceTurn(): void
    {
        $n = count($this->state['seats']);
        $turn = $this->state['turn'];
        for ($offset = 1; $offset <= $n; $offset++) {
            $next = ($turn + $offset) % $n;
            $candidate = $this->state['seats'][$next];
            if (! $candidate['folded'] && ! $this->allIn($candidate) && (! $candidate['acted'] || $candidate['paid'] !== $this->state['price'])) {
                $this->state['turn'] = $next;
                break;
            }
        }
        $this->startClock();
    }

    private function startClock(): void
    {
        unset($this->state['botAt']);
        if ($this->state['mode'] === 'online') {
            $this->state['deadline'] = now()->getTimestamp() + self::TURN_SECONDS;
            if ($this->computerTurn()) {
                $this->state['botAt'] = now()->getTimestampMs() + random_int(500, 750);
            }
        }
    }

    private function finishIfPossible(): bool
    {
        $live = array_filter($this->state['seats'], fn (array $seat): bool => ! $seat['folded']);
        if (count($live) > 1) {
            $active = array_filter($live, fn (array $seat): bool => ! $this->allIn($seat));
            foreach ($active as $seat) {
                if ($seat['paid'] !== $this->state['price'] || (! $seat['acted'] && count($active) > 1)) {
                    return false;
                }
            }
        }
        $this->state['showdown'] = count($live) > 1;
        $this->state['deadline'] = null;
        $this->state['nextAt'] = now()->getTimestamp() + self::BETWEEN_SECONDS;
        unset($this->state['botAt']);
        $best = [-1, -1, -1];
        foreach ($live as $index => $seat) {
            $rank = Cards::rank($seat['cards']);
            if ($rank > $best) {
                $best = $rank;
                $this->state['winner'] = $index;
            }
        }

        return true;
    }

    public function computerTurn(): bool
    {
        return $this->state['winner'] === null && $this->state['seats'][$this->state['turn']]['bot'];
    }

    /** @param array<int, int> $balances */
    public function computer(array $balances = [], bool $allowRaises = true): Computer
    {
        if (! $this->computerTurn()) {
            throw new \LogicException('Only the acting bot can request a decision.');
        }
        $turn = $this->state['turn'];
        $seats = $this->state['seats'];
        $actor = $seats[$turn];
        $actions = $this->actions($balances);
        if (! $allowRaises) {
            unset($actions['raise']);
        }

        // Project public contributions only. Neither identities, balances nor
        // other players' cards, ranks or fold reasons cross this boundary.
        $paid = array_column($seats, 'paid');
        $paid[$turn] += $actions['call'] ?? 0;
        $pot = static fn (int $limit): int => array_sum(array_map(
            static fn (int $amount): int => min($amount, $limit), $paid,
        ));
        $reachable = $pot($paid[$turn]);
        $opponents = [];
        foreach ($seats as $index => $seat) {
            if ($index === $turn || $seat['folded']) {
                continue;
            }
            $committed = $this->allIn($seat);
            $opponent = [
                'action' => $seat['action'],
                'contest' => $committed ? $pot(min($paid[$turn], $seat['paid'])) : $reachable,
            ];
            if ($seat['action'] === 'all-in') {
                if ($seat['paid'] === max(1, $this->state['stake'])) {
                    $opponent['action'] = 'ante';
                } elseif (($seat['shoved'] ?? null) === false) {
                    $opponent['action'] = 'call';
                } elseif (isset($seat['shoveRate'])) {
                    $opponent['shoveRate'] = $seat['shoveRate'];
                }
            }
            // A short caller can only contest contributions up to its own stack.
            if (! $committed && ($actions['call'] ?? 0) > 0 && $seat['paid'] < $paid[$turn]) {
                $opponent['pending'] = $paid[$turn] - $seat['paid'];
            }
            $opponents[] = $opponent;
        }

        return new Computer($actor['cards'], $actions, $reachable, $opponents);
    }

    /** @param array<int, int> $balances */
    public function compute(array $balances = [], bool $allowRaises = true): void
    {
        $decision = $this->computer($balances, $allowRaises);
        $botId = $this->state['seats'][$this->state['turn']]['botId'] ?? null;
        $style = $botId === null ? 0.5 : (crc32($botId) % 101) / 100;
        $move = $decision->choose(focus: $botId === null ? 0.0 : BotPerformance::focus($botId), aggression: $style);
        $this->play($this->state['turn'], $move['action'], $move['amount'] ?? null, $balances);
    }

    public function botDue(): bool
    {
        return $this->computerTurn() && now()->getTimestampMs() >= ($this->state['botAt'] ?? PHP_INT_MAX);
    }

    /** @param array<int, int> $balances */
    public function tick(array $balances = []): void
    {
        if ($this->botDue()) {
            $this->compute($balances);
        } else {
            $this->expireTurn();
        }
    }

    public function hasHumanAllIn(): bool
    {
        foreach ($this->state['seats'] as $seat) {
            if (! $seat['bot'] && ! $seat['folded'] && $this->allIn($seat)) {
                return true;
            }
        }

        return false;
    }

    public function finishDepartedTable(): void
    {
        // Resolve the existing bets when there is nobody left to respond to a raise.
        foreach ($this->state['seats'] as $index => $seat) {
            if (! $seat['bot']) {
                $this->leave($index);
            }
        }
        while ($this->computerTurn()) {
            $this->compute(allowRaises: false);
        }
    }

    public function nextAt(): ?int
    {
        return $this->state['winner'] === null ? null : ($this->state['nextAt'] ?? 0);
    }

    private function cap(): int
    {
        return $this->state['cap'] ?? throw new \LogicException('Missing table stack.');
    }

    public function botReserve(): int
    {
        $total = 0;
        foreach ($this->state['seats'] as $seat) {
            if ($seat['bot']) {
                $total += $seat['stack'] ?? $this->cap();
            }
        }

        return $total;
    }

    public function pot(): int
    {
        return array_sum(array_column($this->state['seats'], 'paid'));
    }

    /**
     * @return array{awards: array<int, int>, refunds: array<int, int>, sources: array<int, array<int, int>>}
     *                                                                                                        Amounts indexed by seat. A winner's sources are indexed by the seats that funded the award.
     */
    public function settlement(): array
    {
        $winner = $this->state['winner'];
        if ($winner === null) {
            if ($this->usesWallet()) {
                $paid = array_column($this->state['seats'], 'paid');
                arsort($paid);
                $highest = array_key_first($paid);
                $amounts = array_values($paid);
                if ($highest !== null && $amounts[0] > ($amounts[1] ?? 0)) {
                    return ['awards' => [], 'refunds' => [$highest => $amounts[0] - ($amounts[1] ?? 0)], 'sources' => []];
                }
            }

            return ['awards' => [], 'refunds' => [], 'sources' => []];
        }
        if (! $this->usesWallet()) {
            return [
                'awards' => [$winner => $this->pot()], 'refunds' => [],
                'sources' => [$winner => array_column($this->state['seats'], 'paid')],
            ];
        }

        $awards = $refunds = $sources = [];
        $seats = $this->state['seats'];
        $levels = array_unique(array_column($seats, 'paid'));
        sort($levels);
        $previous = 0;
        $lastWinner = $winner;
        foreach ($levels as $level) {
            $slice = $level - $previous;
            $previous = $level;
            $contributors = array_filter($seats, fn (array $seat): bool => $seat['paid'] >= $level);
            $best = [-1, -1, -1];
            $tierWinner = null;
            foreach ($contributors as $index => $seat) {
                if (! $seat['folded'] && ($rank = Cards::rank($seat['cards'])) > $best) {
                    $best = $rank;
                    $tierWinner = $index;
                }
            }
            if (count($contributors) === 1) {
                $refunds[array_key_first($contributors)] = $slice;

                continue;
            }
            // If all players in a matched side pot left, their bets stay in the nearest live pot.
            $lastWinner = $tierWinner ?? $lastWinner;
            $awards[$lastWinner] = ($awards[$lastWinner] ?? 0) + count($contributors) * $slice;
            foreach (array_keys($contributors) as $source) {
                $sources[$lastWinner][$source] = ($sources[$lastWinner][$source] ?? 0) + $slice;
            }
        }

        return ['awards' => $awards, 'refunds' => $refunds, 'sources' => $sources];
    }

    /**
     * @param  array<int, int>  $balances
     * @return array<string, mixed>
     */
    public function view(?int $viewer, array $balances = []): array
    {
        $state = $this->state;
        $seats = [];
        $settlement = $this->settlement();
        foreach ($state['seats'] as $index => $seat) {
            $visible = $index === $viewer || ($state['showdown'] && ! $seat['folded']);
            $seats[] = [
                'name' => $seat['name'], 'bot' => $seat['bot'], 'paid' => $seat['paid'],
                'botId' => $seat['botId'] ?? null,
                'allIn' => $this->allIn($seat),
                'awarded' => $settlement['awards'][$index] ?? 0,
                'returned' => $settlement['refunds'][$index] ?? 0,
                'folded' => $seat['folded'], 'action' => $seat['action'],
                'cards' => $visible ? $seat['cards'] : null,
                'rank' => $visible ? Cards::label($seat['cards']) : null,
            ];
        }

        $result = null;
        if ($state['winner'] !== null && $viewer !== null) {
            $mine = $seats[$viewer];
            $net = $mine['awarded'] + $mine['returned'] - $mine['paid'];
            $result = [
                'net' => $net,
                'outcome' => match ($net <=> 0) {
                    1 => 'win',
                    -1 => 'loss',
                    default => 'draw',
                },
            ];
        }

        return [
            'id' => $state['id'], 'mode' => $state['mode'], 'stake' => $state['stake'], 'result' => $result,
            'seats' => $seats, 'turn' => $state['turn'], 'dealer' => $state['dealer'], 'viewer' => $viewer,
            'version' => $state['version'], 'winner' => $state['winner'], 'showdown' => $state['showdown'],
            'deadline' => $state['deadline'], 'turnSeconds' => self::TURN_SECONDS,
            'serverTime' => now()->getTimestampMs(), 'lastMove' => $state['lastMove'] ?? null,
            'pot' => $this->pot(), 'nextAt' => $this->nextAt(),
            'computerTurn' => $this->computerTurn(),
            'toCall' => $state['winner'] === null && $state['turn'] === $viewer
                ? $state['price'] - $state['seats'][$viewer]['paid'] : 0,
            'actions' => (object) ($state['turn'] === $viewer ? $this->actions($balances) : []),
        ];
    }
}

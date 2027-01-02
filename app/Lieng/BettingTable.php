<?php

namespace App\Lieng;

use App\Arcade\BotPerformance;
use Illuminate\Validation\ValidationException;

trait BettingTable
{
    /** @param array{id:?int,bot:bool,botId?:string} $player */
    private static function seatKey(array $player): string
    {
        return $player['bot'] ? 'bot:'.($player['botId'] ?? '') : 'user:'.($player['id'] ?? 'guest');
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
        $amount = $action === 'raise' ? ($amount ?? $this->defaultRaise($actions)) : $actions[$action];
        if ($amount < $actions[$action] || ($action === 'raise' && $amount > $actions['all-in'])) {
            throw ValidationException::withMessages(['amount' => 'Số Vietcoin tố nằm ngoài giới hạn của lượt này.']);
        }
        $usesAllFunds = $this->usesWallet() && ! $current['bot'] && in_array($action, ['raise', 'call', 'all-in'], true)
            && ($balances[$current['id']] ?? 0) === $amount;
        if ($usesAllFunds && ! $confirmed) {
            throw ValidationException::withMessages(['amount' => 'Hãy xác nhận số Vietcoin tất tay.']);
        }

        $this->commitMove($seat, $action, $amount, $usesAllFunds);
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
        $this->play($turn, ($this->state['seats'][$turn]['bet'] ?? $this->state['seats'][$turn]['paid']) === $this->state['price'] ? 'check' : 'fold');

        return true;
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

    public function computerTurn(): bool
    {
        return $this->state['winner'] === null && $this->state['seats'][$this->state['turn']]['bot'];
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
}

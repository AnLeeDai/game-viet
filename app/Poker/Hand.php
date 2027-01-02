<?php

namespace App\Poker;

use App\Arcade\VietcoinAccountant;
use App\Lieng\BettingTable;
use App\Lieng\Cards as Deck;
use App\Lieng\Hand as Lieng;
use Illuminate\Support\Str;
use LogicException;

/**
 * @phpstan-import-type Player from Lieng
 * @phpstan-import-type Settlement from Pots
 *
 * @phpstan-type Seat array{id:?int,name:string,bot:bool,botId?:string,cards:array{int,int},paid:int,bet:int,folded:bool,acted:bool,action:?string,allIn:bool,stack?:int,shoved:bool,shoveRate:float}
 * @phpstan-type State array{game:'poker',id:string,mode:string,stake:int,seats:list<Seat>,turn:int,dealer:int,small:int,big:int,blind:int,price:int,increment:int,board:list<int>,stock:list<int>,version:int,winner:?int,showdown:bool,deadline:?int,nextAt?:int,botAt?:int,lastMove?:array{seat:int,action:string}}
 */
final class Hand
{
    use BettingTable;

    public const TURN_SECONDS = 20;

    public const BETWEEN_SECONDS = 10;

    /** @param State $state */
    public function __construct(private array $state) {}

    /** @return State */
    public function store(): array
    {
        return $this->state;
    }

    /** @param list<Player> $players */
    public static function deal(array $players, string $mode, int $stake, int $dealer, ?self $previous = null): self
    {
        $n = count($players);
        if ($n < 2 || $n > Lieng::MAX_SEATS || $dealer < 0 || $dealer >= $n) {
            throw new LogicException('Invalid Hold’em table.');
        }
        $rates = [];
        if ($previous !== null && $previous->state['stake'] === $stake && $previous->nextAt() !== null) {
            foreach ($previous->state['seats'] as $seat) {
                $rates[self::seatKey($seat)] = $seat['shoveRate'] * .75 + ($seat['shoved'] ? .25 : 0);
            }
        }
        $deck = Deck::deck();
        $blind = $stake ?: 10;
        $small = $n === 2 ? $dealer : ($dealer + 1) % $n;
        $big = ($small + 1) % $n;
        $seats = [];
        foreach ($players as $index => $player) {
            $paid = match ($index) {
                $small => intdiv($blind + 1, 2),
                $big => $blind,
                default => 0,
            };
            $seats[] = $player + [
                'cards' => [$deck[$index], $deck[$index + $n]], 'paid' => $paid, 'bet' => $paid,
                'folded' => false, 'allIn' => false, 'acted' => false, 'action' => null,
                'shoved' => false, 'shoveRate' => $rates[self::seatKey($player)] ?? .1,
            ];
        }
        $hand = new self([
            'game' => 'poker', 'id' => (string) Str::uuid(), 'mode' => $mode, 'stake' => $stake, 'seats' => $seats,
            'dealer' => $dealer, 'small' => $small, 'big' => $big, 'turn' => ($big + 1) % $n,
            'blind' => $blind, 'price' => $blind, 'increment' => $blind, 'board' => [], 'stock' => array_slice($deck, 2 * $n, 5),
            'winner' => null, 'version' => 0, 'showdown' => false, 'deadline' => null,
        ]);
        $hand->startClock();

        return $hand;
    }

    public function usesWallet(): bool
    {
        return $this->state['stake'] > 0;
    }

    private function cap(): int
    {
        return $this->usesWallet() ? VietcoinAccountant::TABLE_STAKES * $this->state['stake'] : 100;
    }

    /** @param Seat $seat */
    private function allIn(array $seat): bool
    {
        return $seat['allIn'];
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string,int>  $stacks
     */
    public function startWalletTurns(array $ids, array $stacks = []): void
    {
        foreach ($this->state['seats'] as &$seat) {
            if ($seat['bot']) {
                $seat['stack'] = $stacks[$seat['botId'] ?? ''] ?? 0;
                if ($seat['stack'] < $this->state['blind']) {
                    throw new LogicException('Insufficient bot funding.');
                }
                $seat['allIn'] = $seat['paid'] === $seat['stack'];
            } else {
                $seat['allIn'] = in_array($seat['id'], $ids, true);
            }
            if ($seat['allIn']) {
                $seat['action'] = 'all-in';
            }
        }
        unset($seat);
        if (! $this->finishIfPossible() && $this->state['seats'][$this->state['turn']]['allIn']) {
            $this->seek($this->state['turn']);
        }
    }

    /**
     * @param  array<int,int>  $balances
     * @return array<string,int>
     */
    public function actions(array $balances = []): array
    {
        $s = $this->state;
        $seat = $s['seats'][$s['turn']];
        if ($s['winner'] !== null || $seat['allIn'] || $seat['folded']) {
            return [];
        }
        $left = $this->usesWallet() && ! $seat['bot'] ? ($balances[$seat['id']] ?? 0) : ($seat['stack'] ?? $this->cap()) - $seat['paid'];
        $due = $s['price'] - $seat['bet'];
        $actions = ['fold' => 0];
        if ($due === 0) {
            $actions['check'] = 0;
        } elseif ($left > 0) {
            $actions['call'] = min($due, $left);
        }
        if ($left <= $due) {
            return $left > 0 ? $actions + ['all-in' => $left] : $actions;
        }
        // Several short raises can cumulatively reopen action to a previous bettor.
        if ($seat['acted'] && $due < $s['increment']) {
            return $actions;
        }
        foreach ($s['seats'] as $i => $other) {
            if ($i !== $s['turn'] && ! $other['folded'] && ! $other['allIn']) {
                $minimum = $due + $s['increment'];
                if ($left >= $minimum) {
                    $actions['raise'] = $minimum;
                }
                $actions['all-in'] = $left;
                break;
            }
        }

        return $actions;
    }

    /** @param array<string,int> $actions */
    private function defaultRaise(array $actions): int
    {
        return $actions['raise'];
    }

    private function commitMove(int $seat, string $action, int $amount, bool $usesAllFunds): void
    {
        $s = &$this->state;
        $current = &$s['seats'][$seat];
        $current['paid'] += $amount;
        $current['bet'] += $amount;
        $current['acted'] = true;
        $current['folded'] = $action === 'fold';
        $current['allIn'] = $usesAllFunds || (($current['bot'] || ! $this->usesWallet()) && $current['paid'] === ($current['stack'] ?? $this->cap()));
        $current['action'] = $current['allIn'] ? 'all-in' : $action;
        if ($current['bet'] > $s['price']) {
            $s['increment'] = max($s['increment'], $current['bet'] - $s['price']);
            $s['price'] = $current['bet'];
            $current['shoved'] = $current['allIn'];
        }
        $s['lastMove'] = ['seat' => $seat, 'action' => $current['action']];
        $s['version']++;
        unset($current);
        if (! $this->finishIfPossible()) {
            $this->seek($seat);
        }
    }

    private function seek(int $after): void
    {
        $s = &$this->state;
        $n = count($s['seats']);
        for ($offset = 1; $offset <= $n; $offset++) {
            $next = ($after + $offset) % $n;
            $seat = $s['seats'][$next];
            if (! $seat['folded'] && ! $seat['allIn'] && (! $seat['acted'] || $seat['bet'] < $s['price'])) {
                $s['turn'] = $next;
                $this->startClock();

                return;
            }
        }
        throw new LogicException('No eligible Hold’em player.');
    }

    /** True when the street closed, including automatic runouts. */
    private function finishIfPossible(): bool
    {
        $s = &$this->state;
        $live = array_filter($s['seats'], fn ($seat) => ! $seat['folded']);
        $active = array_filter($live, fn ($seat) => ! $seat['allIn']);
        if (count($live) > 1) {
            foreach ($active as $seat) {
                if ($seat['bet'] < $s['price'] || (! $seat['acted'] && count($active) > 1)) {
                    return false;
                }
            }
            if ($s['stock']) {
                $draw = count($active) < 2 ? count($s['stock']) : ($s['board'] ? 1 : 3);
                $s['board'] = [...$s['board'], ...array_splice($s['stock'], 0, $draw)];
                if (count($active) > 1) {
                    $s['price'] = 0;
                    $s['increment'] = $s['blind'];
                    foreach ($s['seats'] as &$player) {
                        $player['bet'] = 0;
                        $player['acted'] = false;
                        if (! $player['folded'] && ! $player['allIn']) {
                            $player['action'] = null;
                        }
                    }
                    unset($player);
                    $this->seek($s['dealer']);

                    return true;
                }
            }
        }
        $s['showdown'] = count($live) > 1;
        $s['deadline'] = null;
        unset($s['botAt']);
        $s['nextAt'] = now()->getTimestamp() + self::BETWEEN_SECONDS;
        $ranks = $this->ranks();
        if (! $ranks) {
            throw new LogicException('No live player at showdown.');
        }
        $s['winner'] = array_keys($ranks, max($ranks), true)[0];

        return true;
    }

    /** @return array<int,non-empty-list<int>> */
    private function ranks(): array
    {
        $s = $this->state;
        $ranks = [];
        $n = count($s['seats']);
        for ($offset = 1; $offset <= $n; $offset++) {
            $i = ($s['dealer'] + $offset) % $n;
            if (! $s['seats'][$i]['folded']) {
                $ranks[$i] = Cards::rank([...$s['seats'][$i]['cards'], ...$s['board']]);
            }
        }

        return $ranks;
    }

    /** @return Settlement */
    public function settlement(): array
    {
        return $this->state['winner'] === null ? ['awards' => [], 'refunds' => [], 'sources' => []]
            : Pots::split(array_column($this->state['seats'], 'paid'), $this->ranks());
    }

    /** @param array<int,int> $balances */
    public function computer(array $balances = [], bool $allowRaises = true): Computer
    {
        if (! $this->computerTurn()) {
            throw new LogicException('It is not a bot turn.');
        }
        $s = $this->state;
        $me = $s['seats'][$s['turn']];
        $actions = $this->actions($balances);
        if (! $allowRaises) {
            unset($actions['raise']);
        }
        $call = $actions['call'] ?? 0;
        $reachable = $call;
        $opponents = $pending = 0;
        $pressure = 0.0;
        foreach ($s['seats'] as $i => $seat) {
            $reachable += min($seat['paid'], $me['paid'] + $call);
            if ($i !== $s['turn'] && ! $seat['folded']) {
                $opponents++;
                if (! $seat['allIn'] && $seat['bet'] < $s['price']) {
                    $pending++;
                }
                if ($seat['shoved']) {
                    $pressure = max($pressure, 1 - $seat['shoveRate']);
                } elseif ($seat['action'] === 'raise') {
                    $pressure = max($pressure, .4);
                }
            }
        }

        return new Computer($me['cards'], $s['board'], $actions, $opponents, $reachable, $pressure, $pending);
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
                'bet' => $seat['bet'], 'name' => $seat['name'], 'bot' => $seat['bot'], 'paid' => $seat['paid'],
                'botId' => $seat['botId'] ?? null,
                'allIn' => $this->allIn($seat),
                'awarded' => $settlement['awards'][$index] ?? 0,
                'returned' => $settlement['refunds'][$index] ?? 0,
                'folded' => $seat['folded'], 'action' => $seat['action'],
                'cards' => $visible ? $seat['cards'] : null,
                'rank' => $visible ? Cards::label([...$seat['cards'], ...$state['board']]) : null,
            ];
        }

        $result = null;
        if ($state['winner'] !== null && $viewer !== null) {
            $mine = $seats[$viewer];
            $net = $mine['awarded'] + $mine['returned'] - $mine['paid'];
            $result = [
                'net' => $net,
                'outcome' => $mine['folded'] ? 'loss' : match ($net <=> 0) {
                    1 => 'win',
                    -1 => 'loss',
                    default => 'draw',
                },
            ];
        }

        return [
            'poker' => [
                'board' => $state['board'], 'small' => $state['small'], 'big' => $state['big'],
                'remaining' => ! $this->usesWallet() && $viewer !== null ? $this->cap() - $seats[$viewer]['paid'] : null,
                'blind' => $state['blind'], 'price' => $state['price'],
                'winners' => array_keys($settlement['awards']),
                'street' => match (count($state['board'])) {
                    0 => 'Pre-flop', 3 => 'Flop', 4 => 'Turn', 5 => 'River',
                    default => throw new LogicException('Invalid board.'),
                },
            ],
            'id' => $state['id'], 'mode' => $state['mode'], 'stake' => $state['stake'], 'result' => $result,
            'seats' => $seats, 'turn' => $state['turn'], 'dealer' => $state['dealer'], 'viewer' => $viewer,
            'version' => $state['version'], 'winner' => $state['winner'], 'showdown' => $state['showdown'],
            'deadline' => $state['deadline'], 'turnSeconds' => self::TURN_SECONDS,
            'serverTime' => now()->getTimestampMs(), 'lastMove' => $state['lastMove'] ?? null,
            'pot' => $this->pot(), 'nextAt' => $this->nextAt(),
            'computerTurn' => $this->computerTurn(),
            'toCall' => $state['winner'] === null && $state['turn'] === $viewer
                ? $state['price'] - $state['seats'][$viewer]['bet'] : 0,
            'actions' => (object) ($state['turn'] === $viewer ? $this->actions($balances) : []),
        ];
    }
}

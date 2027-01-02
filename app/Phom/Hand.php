<?php

namespace App\Phom;

use App\Arcade\BotPerformance;
use App\Lieng\Cards;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-import-type Player from \App\Lieng\Hand
 * @phpstan-import-type Layout from Melds
 * @phpstan-import-type Totals from Settlement
 * @phpstan-import-type Payment from Settlement
 *
 * @phpstan-type Seat array{id:?int,name:string,bot:bool,botId?:string,cards:list<int>,paid:int,folded:bool,taken:list<int>,discards:list<int>,layout?:Layout,place?:int,focus?:float}
 * @phpstan-type Capture array{from:int,to:int,last:bool,card:int,round?:int}
 * @phpstan-type State array{game:'phom',id:string,mode:string,stake:int,dealer:int,turn:int,version:int,seats:list<Seat>,stock:list<int>,top:?int,from:?int,captures:list<Capture>,rounds?:int,laid:list<int>,winner:?int,u:bool,liable:?int,deadline:?int,botAt?:int,nextAt?:int,action?:string,picked?:int,posted?:list<Payment>}
 */
final class Hand
{
    public const MAX_SEATS = 4;

    private const TURN_SECONDS = 25;

    /** @param State $state */
    public function __construct(private array $state) {}

    /** @param list<Player> $players */
    public static function deal(array $players, string $mode, int $stake, int $dealer): self
    {
        if (count($players) < 2 || count($players) > self::MAX_SEATS || ! isset($players[$dealer])) {
            throw new \InvalidArgumentException('Invalid Phỏm table');
        }
        // Keep the same skill profile throughout a hand, including after reconnect.
        $bots = array_column($players, 'botId');
        $profiles = $bots ? DB::table('bot_performances')->whereIn('bot_id', $bots)->get()->keyBy('bot_id')->all() : [];
        $stock = Cards::deck();
        $seats = [];
        foreach ($players as $i => $player) {
            if (isset($player['botId'])) {
                $player['focus'] = BotPerformance::summary($profiles[$player['botId']] ?? null)['focus'];
            }
            $cards = array_splice($stock, 0, $i === $dealer ? 10 : 9);
            sort($cards);
            $seats[] = $player + ['cards' => $cards, 'paid' => 0, 'folded' => false, 'taken' => [], 'discards' => []];
        }
        $hand = new self([
            'game' => 'phom', 'id' => (string) Str::uuid(), 'mode' => $mode, 'stake' => $stake, 'dealer' => $dealer,
            'turn' => $dealer, 'version' => 0, 'seats' => $seats, 'stock' => $stock, 'top' => null, 'from' => null, 'captures' => [],
            // The dealer's first discard consumes no stock. Check the last
            // partial round against the actual stock after any captures.
            'rounds' => (int) ceil((count($stock) + 1) / count($seats)),
            'posted' => [], 'laid' => [], 'winner' => null, 'u' => false, 'liable' => null, 'deadline' => null,
        ]);
        $hand->schedule();
        for ($i = 0; $i < count($players); $i++) {
            if ($hand->checkU(($dealer + $i) % count($players))) {
                break;
            }
        }

        return $hand;
    }

    /** @return State */
    public function store(): array
    {
        return $this->state;
    }

    public function viewersSeat(int $id): ?int
    {
        foreach ($this->state['seats'] as $i => $seat) {
            if ($seat['id'] === $id) {
                return $i;
            }
        }

        return null;
    }

    public function usesWallet(): bool
    {
        return $this->state['stake'] > 0;
    }

    public function botReserve(): int
    {
        return count(array_filter($this->state['seats'], fn (array $seat): bool => $seat['bot'])) * $this->state['stake'];
    }

    public function nextAt(): ?int
    {
        return $this->state['nextAt'] ?? null;
    }

    public function computerTurn(): bool
    {
        return $this->state['winner'] === null && $this->state['seats'][$this->state['turn']]['bot'];
    }

    private function schedule(): void
    {
        unset($this->state['botAt']);
        $this->state['deadline'] = null;
        if ($this->state['mode'] === 'online' && $this->state['winner'] === null) {
            $this->state['deadline'] = now()->getTimestamp() + self::TURN_SECONDS;
            if ($this->computerTurn()) {
                $this->state['botAt'] = now()->getTimestampMs() + 500;
            }
        }
    }

    public function botDue(): bool
    {
        return $this->computerTurn() && now()->getTimestampMs() >= ($this->state['botAt'] ?? PHP_INT_MAX);
    }

    /** @param array<int,int> $balances */
    public function tick(array $balances = []): void
    {
        if ($this->botDue()) {
            $this->compute();
        } elseif (($this->state['deadline'] ?? PHP_INT_MAX) <= now()->getTimestamp()) {
            $i = $this->state['turn'];
            if (count($this->state['seats'][$i]['cards']) === 9) {
                $this->play($i, 'draw', null);
            } else {
                $this->play($i, 'discard', $this->computer()->discard());
            }
        }
    }

    private function nextSeat(int $i): ?int
    {
        $seats = $this->state['seats'];
        for ($step = 1; $step <= count($seats); $step++) {
            $next = ($i + $step) % count($seats);
            if (! $seats[$next]['folded'] && ! isset($seats[$next]['layout'])) {
                return $next;
            }
        }

        return null;
    }

    private function rounds(): int
    {
        // Hands already open at deployment used four turns.
        return $this->state['rounds'] ?? 4;
    }

    private function shortFinalRound(): bool
    {
        $rounds = $this->rounds();
        $playing = array_filter($this->state['seats'], static fn (array $seat): bool => ! $seat['folded']);
        if (count($this->state['stock']) >= count($playing)
            || ! array_all($playing, static fn (array $seat): bool => count($seat['discards']) === $rounds - 1)) {
            return false;
        }
        $this->state['rounds'] = $rounds - 1;
        // Lay in the same order as the completed round, including a rotating dealer.
        $count = count($this->state['seats']);
        for ($step = 0; $step < $count; $step++) {
            $i = ($this->state['dealer'] + $step) % $count;
            if (isset($playing[$i])) {
                $this->state['laid'][] = $i;
            }
        }

        return true;
    }

    public function computer(): Computer
    {
        $i = $this->state['turn'];
        $seat = $this->state['seats'][$i];
        $seen = [];
        foreach ($this->state['seats'] as $other) {
            array_push($seen, ...$other['discards']);
            foreach ($other['layout']['melds'] ?? [] as $group) {
                array_push($seen, ...$group);
            }
        }
        $next = $this->nextSeat($i);

        return new Computer($seat['cards'], $seat['taken'], $seen, $this->state['seats'][$next]['taken'] ?? [],
            count($seat['discards']) + 1 === $this->rounds(), 1.0 + ($seat['focus'] ?? 0.0));
    }

    /** @param array<int,int> $balances */
    public function compute(array $balances = []): void
    {
        if (! $this->computerTurn()) {
            throw ValidationException::withMessages(['action' => 'Chưa tới lượt máy.']);
        }
        $i = $this->state['turn'];
        $top = $this->state['top'];
        $bot = $this->computer();
        if (count($this->state['seats'][$i]['cards']) === 9) {
            $this->play($i, $top !== null && $bot->take($top) ? 'take' : 'draw', null);
        } else {
            $this->play($i, 'discard', $bot->discard());
        }
    }

    private function canTake(): bool
    {
        $card = $this->state['top'];
        $seat = $this->state['seats'][$this->state['turn']];

        return $card !== null && count($seat['cards']) === 9 && Melds::best([...$seat['cards'], $card], [...$seat['taken'], $card]) !== null;
    }

    public function play(int $i, string $action, ?int $card): void
    {
        $state = &$this->state;
        if ($state['winner'] !== null || $state['turn'] !== $i || ! isset($state['seats'][$i])) {
            throw ValidationException::withMessages(['action' => 'Chưa tới lượt bạn hoặc ván đã kết thúc.']);
        }
        $seat = &$state['seats'][$i];
        if (count($seat['cards']) === 9) {
            $from = $state['from'];
            if ($action === 'take' && $from !== null && $state['top'] !== null && $this->canTake()) {
                $picked = $state['top'];
                $seat['taken'][] = $picked;
                $round = count($state['seats'][$from]['discards']);
                $state['captures'][] = ['from' => $from, 'to' => $i, 'card' => $picked, 'round' => $round, 'last' => $round === $this->rounds()];
            } elseif ($action === 'draw' && $state['stock']) {
                $picked = array_pop($state['stock']);
            } else {
                throw ValidationException::withMessages(['action' => 'Bốc bài hoặc ăn lá vừa đánh để tạo phỏm hợp lệ.']);
            }
            $seat['cards'][] = $picked;
            $state['picked'] = $picked;
            sort($seat['cards']);
            $state['top'] = $state['from'] = null;
            $state['action'] = $action;
            $state['version']++;
            $this->checkU($i);
        } else {
            if ($action !== 'discard' || $card === null || ! in_array($card, $seat['cards'], true)) {
                throw ValidationException::withMessages(['card' => 'Hãy chọn một lá trên tay để đánh.']);
            }
            $cards = array_values(array_diff($seat['cards'], [$card]));
            $layout = Melds::best($cards, $seat['taken']);
            if (in_array($card, $seat['taken'], true) || ! $layout) {
                throw ValidationException::withMessages(['card' => 'Cần giữ phỏm chứa lá đã ăn.']);
            }
            $seat['cards'] = $cards;
            $seat['discards'][] = $card;
            unset($state['picked']);
            $state['top'] = $card;
            $state['from'] = $i;
            $state['action'] = $action;
            $state['version']++;
            if (count($seat['discards']) === $this->rounds() || ! $layout['dead']) {
                $seat['layout'] = $layout;
                $state['laid'][] = $i;
            }
            $next = $this->nextSeat($i);
            if (! $layout['dead']) {
                $this->finish($i);
            } elseif ($next === null || $this->shortFinalRound()) {
                $this->finish();
            } else {
                $state['turn'] = $next;
            }
        }
        $this->schedule();
    }

    private function checkU(int $i): bool
    {
        $seat = $this->state['seats'][$i];
        $layout = Melds::best($seat['cards'], $seat['taken']);
        if (! $layout || count($layout['dead']) > count($seat['cards']) - 9) {
            return false;
        }
        if ($layout['dead']) {
            $this->play($i, 'discard', $layout['dead'][0]);
        } else {
            $this->state['seats'][$i]['layout'] = $layout;
            $this->state['laid'][] = $i;
            $this->finish($i);
        }

        return true;
    }

    public function leave(int $i): void
    {
        if ($this->state['winner'] !== null || $this->state['seats'][$i]['folded']) {
            return;
        }
        $this->state['seats'][$i]['folded'] = true;
        $this->state['version']++;
        $next = $this->nextSeat($i);
        if ($next === null || count(array_filter($this->state['seats'], fn (array $seat): bool => ! $seat['folded'])) <= 1) {
            $this->finish();
        } elseif ($this->state['turn'] === $i) {
            unset($this->state['picked']);
            $this->state['turn'] = $next;
            $this->state['from'] = $this->state['top'] = null;
            $this->schedule();
        }
    }

    public function finishDepartedTable(): void
    {
        if ($this->state['winner'] === null) {
            $this->finish();
        }
    }

    private function finish(?int $u = null): void
    {
        $s = &$this->state;
        $order = [];
        foreach ($s['seats'] as $i => &$seat) {
            $seat['layout'] ??= Melds::best($seat['cards'], $seat['taken']) ?? throw new \LogicException('Broken meld');
            $laid = array_search($i, $s['laid'], true);
            $order[$i] = [$seat['folded'], $i !== $u, empty($seat['layout']['melds']), $seat['layout']['score'], $laid === false ? self::MAX_SEATS + $i : $laid];
        }
        unset($seat);
        asort($order);
        $s['winner'] = array_key_first($order);
        foreach (array_keys($order) as $place => $i) {
            $s['seats'][$i]['place'] = $place + 1;
        }
        $s['u'] = $u !== null;
        if ($u !== null) {
            $fed = [];
            foreach ($s['captures'] as $capture) {
                if ($capture['to'] === $u) {
                    $from = $capture['from'];
                    $fed[$from] = ($fed[$from] ?? 0) + 1;
                    if ($capture['last'] || $fed[$from] === 3) {
                        $s['liable'] = $from;
                    }
                }
            }
        }
        $s['nextAt'] = now()->getTimestamp() + 12;
        $this->schedule();
    }

    /** @param  Payment  $payment */
    public function recordPayment(array $payment): void
    {
        $this->state['posted'][] = $payment;
        $this->state['seats'][$payment['from']]['paid'] += $payment['amount'];
    }

    /** @return Totals */
    public function settlement(): array
    {
        return Settlement::calculate($this->state);
    }

    /**
     * @param  array<int,int>  $balances
     * @return array<string,mixed>
     */
    public function view(?int $viewer, array $balances = []): array
    {
        $s = $this->state;
        $done = $s['winner'] !== null;
        $totals = $this->settlement();
        $seats = [];
        $details = [];
        foreach ($s['seats'] as $i => $seat) {
            $visible = $viewer === $i || ($done && ! $seat['folded']);
            $layout = $seat['layout'] ?? null;
            $rank = ! $done ? null : match (true) {
                $seat['folded'] => 'Bỏ ván',
                $s['u'] && $s['winner'] === $i => 'Ù',
                ! $layout || ! $layout['melds'] => 'Móm',
                default => $layout['score'].' điểm'
            };
            $seats[] = ['name' => $seat['name'], 'bot' => $seat['bot'], 'botId' => $seat['botId'] ?? null, 'paid' => $totals['debits'][$i] + $totals['refunds'][$i],
                'awarded' => $totals['awards'][$i], 'returned' => $totals['refunds'][$i], 'allIn' => false, 'folded' => $seat['folded'],
                'action' => null, 'cards' => $visible ? $seat['cards'] : null, 'rank' => $rank];
            $details[] = ['taken' => $seat['taken'], 'discards' => $seat['discards'], 'count' => count($seat['cards']),
                'place' => $seat['place'] ?? null, 'melds' => $seat['folded'] ? [] : ($layout['melds'] ?? []),
                'dead' => $visible ? ($layout['dead'] ?? []) : []];
        }
        $mine = $viewer !== null && ! $done && $viewer === $s['turn'];
        $current = $s['seats'][$s['turn']];
        $draw = count($current['cards']) === 9 && $s['stock'] !== [];
        $canTake = $mine && $this->canTake();
        $last = $s['from'] !== null && count($s['seats'][$s['from']]['discards']) === $this->rounds();
        $mineSeat = $viewer === null ? null : $s['seats'][$viewer];
        $arrangement = $mineSeat === null ? null : Melds::best($mineSeat['cards'], $mineSeat['taken']);
        $net = $viewer === null ? 0 : $totals['awards'][$viewer] - $totals['debits'][$viewer];

        return [
            'id' => $s['id'], 'mode' => $s['mode'], 'stake' => $s['stake'],
            'seats' => $seats, 'turn' => $s['turn'], 'dealer' => $s['dealer'], 'viewer' => $viewer,
            'version' => $s['version'], 'winner' => $s['winner'], 'showdown' => $done, 'result' => $done && $viewer !== null
                ? ['net' => $net, 'outcome' => $s['winner'] === $viewer ? 'win' : 'loss'] : null,
            'deadline' => $s['deadline'], 'serverTime' => now()->getTimestampMs(), 'turnSeconds' => self::TURN_SECONDS,
            'lastMove' => null, 'computerTurn' => $this->computerTurn(), 'pot' => 0, 'nextAt' => $this->nextAt(), 'actions' => (object) [], 'toCall' => 0,
            'phom' => ['rounds' => $this->rounds(), 'groups' => $arrangement['melds'] ?? [], 'stock' => count($s['stock']), 'top' => $s['top'], 'from' => $s['from'], 'details' => $details,
                'picked' => $mine ? ($s['picked'] ?? null) : null, 'canDraw' => $mine && $draw, 'canTake' => $canTake,
                'takeUnits' => $canTake ? Settlement::captureUnits(count($current['taken']) + 1, $last) : null,
                'discardable' => $mine && ! $draw ? array_keys(Melds::choices($current['cards'], $current['taken'])) : [],
                'action' => $s['action'] ?? null, 'u' => $s['u'], 'liable' => $s['liable'], 'payments' => $totals['payments']],
        ];
    }
}

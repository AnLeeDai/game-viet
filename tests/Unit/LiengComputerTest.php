<?php

use App\Arcade\GameBots;
use App\Lieng\Computer;
use App\Lieng\Hand;
use Random\Engine\Mt19937;
use Random\Randomizer;

test('only a bot on turn gets a decision and changing every hidden hand cannot affect it', function (string $mode) {
    $players = [
        ['id' => 41, 'name' => 'Player', 'bot' => false],
        ...GameBots::liengSeats(5),
    ];
    $state = Hand::deal($players, $mode, 100, 0)->store();
    expect(fn () => (new Hand($state))->computer())->toThrow(LogicException::class);

    foreach (range(1, 5) as $turn) {
        $state['turn'] = $turn;
        $state['seats'][$turn]['stack'] = 300;
        $state['seats'][$turn]['cards'] = [0, 7, 14];
        $other = $state;
        $other['id'] = 'different-table';
        $unknown = array_values(array_diff(range(0, 51), [0, 7, 14]));
        $offset = 0;
        foreach ($players as $seat => $player) {
            if ($seat === $turn) {
                continue;
            }
            $state['seats'][$seat]['cards'] = array_slice($unknown, $offset, 3);
            $other['seats'][$seat]['cards'] = array_slice(array_reverse($unknown), $offset, 3);
            $other['seats'][$seat]['name'] = 'Different';
            $offset += 3;
        }
        $one = (new Hand($state))->computer([41 => 100]);
        $two = (new Hand($other))->computer([41 => 500000]);
        $allowed = new Computer([0, 7, 14], ['check' => 0, 'fold' => 0, 'raise' => 1, 'all-in' => 200],
            600, array_fill(0, 5, ['action' => null, 'contest' => 600]));
        expect($one)->toEqual($allowed)->and($two)->toEqual($allowed);
        foreach ([17, 31] as $seed) {
            expect($one->choose(new Randomizer(new Mt19937($seed))))
                ->toBe($two->choose(new Randomizer(new Mt19937($seed))));
        }
    }
})->with(['computer', 'online']);

test('a bot protects its side pot against a short stack and ignores folded opponents', function () {
    $state = Hand::deal(GameBots::liengSeats(4), 'computer', 100, 0)->store();
    $state['seats'][0]['stack'] = 300;
    $state['seats'][0]['cards'] = [0, 7, 14];
    $state['seats'][1]['folded'] = true;
    $state['seats'][2]['allIn'] = true;
    $state['seats'][2]['action'] = 'all-in';
    $state['seats'][3]['paid'] = 250;
    $state['seats'][3]['action'] = 'raise';
    $state['price'] = 250;

    expect((new Hand($state))->computer())->toEqual(new Computer(
        [0, 7, 14], ['call' => 150, 'fold' => 0, 'raise' => 151, 'all-in' => 200], 700,
        [['action' => 'ante', 'contest' => 400], ['action' => 'raise', 'contest' => 700]],
    ));
});

test('a weak hand can fold while an unbeatable hand takes value within legal limits', function (int $players) {
    $opponents = array_fill(0, $players - 1, ['action' => 'raise', 'contest' => 600]);
    $legal = ['call' => 150, 'fold' => 0, 'raise' => 151, 'all-in' => 200];
    $weak = new Computer([0, 1, 16], $legal, 600, $opponents);
    $strong = new Computer([48, 49, 50], $legal, 600, $opponents);
    $callOnly = new Computer([48, 49, 50], ['call' => 150, 'fold' => 0], 600, $opponents);
    $random = new Randomizer(new Mt19937(7));
    expect($weak->choose($random)['action'])->toBe('fold')
        ->and($strong->choose($random)['action'])->toBe('all-in')
        ->and($callOnly->choose($random)['action'])->toBe('call');
})->with([2, 6]);

test('the same six-point hand calls a cheap raise but folds to heavy pressure', function () {
    $opponents = [['action' => 'raise', 'contest' => 1000]];
    $cheap = new Computer([1, 9, 35], ['call' => 50, 'fold' => 0], 1000, $opponents);
    $expensive = new Computer([1, 9, 35], ['call' => 300, 'fold' => 0], 1000, $opponents);
    foreach ([1, 42, 99] as $seed) {
        $random = new Randomizer(new Mt19937($seed));
        expect($cheap->choose($random)['action'])->toBe('call')
            ->and($expensive->choose($random)['action'])->toBe('fold');
    }
});

test('six-seat value bets can leave chips behind and stay within the same limits as a human', function () {
    $bot = new Computer([48, 49, 50], ['check' => 0, 'fold' => 0, 'raise' => 1, 'all-in' => 200], 600,
        array_fill(0, 5, ['action' => null, 'contest' => 600]));
    $random = new Randomizer(new Mt19937(2026));
    $actions = [];
    for ($i = 0; $i < 12; $i++) {
        $move = $bot->choose($random);
        $actions[] = $move['action'];
        if ($move['action'] === 'raise') {
            expect($move['amount'])->toBeBetween(1, 199);
        }
    }
    expect($actions)->toContain('raise', 'all-in');
});

test('a checked pot allows a selective steal while an all-in shuts down the bluff', function () {
    $moves = ['check' => 0, 'fold' => 0, 'raise' => 1, 'all-in' => 400];
    $weak = new Computer([0, 8, 22], $moves, 200, [['action' => 'check', 'contest' => 200]]);
    $committed = new Computer([0, 8, 22], $moves, 200, [['action' => 'all-in', 'contest' => 200]]);
    expect($weak->choose(new Randomizer(new Mt19937(5)))['action'])->toBe('raise')
        ->and($weak->choose(new Randomizer(new Mt19937(0)))['action'])->toBe('check')
        ->and($committed->choose(new Randomizer(new Mt19937(5)))['action'])->toBe('check');
});

test('a strong hand can disguise its strength but does not check away its last chance to bet', function () {
    $moves = ['check' => 0, 'fold' => 0, 'raise' => 1, 'all-in' => 400];
    $first = new Computer([48, 49, 50], $moves, 200, [['action' => null, 'contest' => 200]]);
    $last = new Computer([48, 49, 50], $moves, 200, [['action' => 'check', 'contest' => 200]]);
    expect($first->choose(new Randomizer(new Mt19937(5)))['action'])->toBe('check')
        ->and($last->choose(new Randomizer(new Mt19937(5)))['action'])->toBeIn(['raise', 'all-in']);
});

test('a seven-point hand can catch a repeated shove and does not panic after losses', function () {
    $legal = ['call' => 400, 'all-in' => 400, 'fold' => 0];
    $pick = function (array $cards, float $rate, float $focus) use ($legal) {
        $bot = new Computer($cards, $legal, 1000, [['action' => 'all-in', 'contest' => 1000, 'shoveRate' => $rate]]);

        return $bot->choose(new Randomizer(new Mt19937(42)), focus: $focus)['action'];
    };
    foreach ([0.0, 1.0] as $focus) {
        expect($pick([1, 13, 35], 0.05, $focus))->toBe('fold')
            ->and($pick([1, 13, 35], 0.95, $focus))->toBe('call')
            ->and($pick([1, 9, 35], Computer::INITIAL_SHOVE_RATE, $focus))->toBe('fold')
            ->and($pick([1, 9, 35], 0.95, $focus))->toBe('call')
            ->and($pick([0, 1, 16], 0.95, $focus))->toBe('fold')
            ->and($pick([48, 49, 50], 0.05, $focus))->toBe('call');
    }
});

test('the public read follows the bettor across seats, decays and resets at another stake', function () {
    $bettor = ['id' => 17, 'name' => 'Player', 'bot' => false];
    $bot = GameBots::liengSeats(1)[0];
    $players = [$bettor, $bot];
    $previous = null;
    foreach (range(1, 8) as $round) {
        $hand = Hand::deal($players, 'online', 100, 0, $previous);
        $hand->startWalletTurns([], [$bot['botId'] => 500]);
        $hand->play(0, $round % 2 ? 'all-in' : 'raise', 400, [17 => 400]);
        $hand->play(1, 'fold');
        $previous = Hand::restore($hand->store());
    }
    $hand = Hand::deal([$bot, $bettor], 'online', 100, 1, $previous);
    $rate = $hand->store()['seats'][1]['shoveRate'];
    expect($rate)->toBeGreaterThan(0.9)
        ->and($hand->store()['seats'][0]['shoveRate'])->toBeLessThan(0.1)
        ->and($hand->view(0)['seats'][1])->not->toHaveKeys(['shoveRate', 'shoved']);
    $hand->play(1, 'check');
    $hand->play(0, 'check');
    $again = Hand::deal($players, 'online', 100, 0, $hand);
    expect($again->store()['seats'][0]['shoveRate'])->toBeLessThan($rate)
        ->and(Hand::deal($players, 'online', 200, 0, $hand)->store()['seats'][0]['shoveRate'])->toBe(Computer::INITIAL_SHOVE_RATE)
        ->and(Hand::deal([['id' => 18] + $bettor, $bot], 'online', 100, 0, $hand)->store()['seats'][0]['shoveRate'])->toBe(Computer::INITIAL_SHOVE_RATE);
});

test('a forced ante and an all-in call are not evidence of a shove', function () {
    $players = [
        ['id' => 1, 'bot' => false, 'name' => 'First'],
        ['id' => 2, 'bot' => false, 'name' => 'Short'],
        ['id' => 3, 'bot' => false, 'name' => 'Forced'],
        ...GameBots::liengSeats(1),
    ];
    $hand = Hand::deal($players, 'online', 100, 0);
    $hand->startWalletTurns([3], ['lieng-1' => 500]);
    $hand->play(0, 'all-in', 4900, [1 => 4900, 2 => 200]);
    $hand->play(1, 'all-in', 200, [2 => 200]);
    $s = $hand->store();
    $expected = new Computer($s['seats'][3]['cards'], ['call' => 400, 'fold' => 0, 'all-in' => 400], 1400, [
        ['action' => 'all-in', 'contest' => 1400, 'shoveRate' => Computer::INITIAL_SHOVE_RATE],
        ['action' => 'call', 'contest' => 1000],
        ['action' => 'ante', 'contest' => 400],
    ]);
    expect($hand->computer())->toEqual($expected)
        ->and($hand->view(3)['seats'][1]['action'])->toBe('all-in');
    $hand->play(3, 'call');
    $next = Hand::deal($players, 'online', 100, 2, $hand);
    $seats = $next->store()['seats'];
    expect($seats[0]['shoveRate'])->toBeGreaterThan(Computer::INITIAL_SHOVE_RATE);
    foreach ([1, 2, 3] as $index) {
        expect($seats[$index]['shoveRate'])->toBe(Computer::INITIAL_SHOVE_RATE);
    }
});

test('the decision projects only reachable public bets and ignores private cards after a shove', function () {
    $players = [['id' => 41, 'name' => 'Player', 'bot' => false], ...GameBots::liengSeats(5)];
    $hand = Hand::deal($players, 'computer', 100, 0);
    $hand->startWalletTurns([], array_fill_keys(array_column($players, 'botId'), 500));
    $hand->play(0, 'all-in', 4900, [41 => 4900]);
    $state = $hand->store();
    $state['seats'][0]['shoveRate'] = 0.95;
    $state['seats'][1]['cards'] = [0, 16, 32];
    $opponents = [['action' => 'all-in', 'contest' => 1400, 'shoveRate' => 0.95],
        ...array_fill(0, 4, ['action' => null, 'contest' => 1400, 'pending' => 400])];
    $bot = (new Hand($state))->computer();
    expect($bot)->toEqual(new Computer([0, 16, 32], ['call' => 400, 'fold' => 0, 'all-in' => 400], 1400, $opponents));
    $state['seats'][0]['cards'] = [48, 49, 50];
    $state['seats'][0]['paid'] = $state['price'] = 500;
    $state['seats'][3]['stack'] = 10000;
    expect((new Hand($state))->computer())->toEqual($bot)
        ->and($bot->choose(new Randomizer(new Mt19937(42)))['action'])->toBe('call');
});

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
        [['action' => 'all-in', 'contest' => 400], ['action' => 'raise', 'contest' => 700]],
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

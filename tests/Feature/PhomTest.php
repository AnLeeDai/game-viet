<?php

use App\Arcade\GameBots;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Lieng\Rooms;
use App\Models\LiengRoom;
use App\Models\LiengWager;
use App\Models\User;
use App\Models\VietcoinEntry;
use App\Phom\Hand;
use App\Phom\Melds;
use App\Phom\Settlement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

function phomState(): array
{
    $players = array_map(fn (int $id) => ['id' => $id, 'name' => "P$id", 'bot' => false], range(1, 4));
    do {
        $hand = Hand::deal($players, 'online', 100, 0);
    } while ($hand->nextAt() !== null);

    return $hand->store();
}

test('Phỏm optimizes overlapping melds, keeps separate captures and extends runs in either direction', function () {
    expect(Melds::best([0, 4, 8, 9, 10, 11, 21])['dead'])->toBe([21])
        ->and(Melds::best([0, 4, 8], [0, 4]))->toBeNull()
        ->and(Melds::best([0, 4, 8, 9, 10], [0, 9]))->toBeNull()
        ->and(Melds::best([44, 48, 0])['score'])->toBe(26)
        ->and(Melds::best([0, 4, 8, 25, 26, 27, 49, 50, 51], [8, 25, 51])['score'])->toBe(0);
    $layout = Melds::best([4, 8, 24, 28, 41, 42, 43], [], [10 => [12, 16, 20]]);
    expect($layout['dead'])->toBe([])->and($layout['sent'][10])->toEqualCanonicalizing([4, 8, 24, 28]);
    expect(Melds::best([4, 8], [], [[12, 16, 20]])['sent'])->toBe([]);
});

test('Phỏm refuses illegal takes, foreign cards, broken captured melds and out of turn play', function () {
    $s = phomState();
    $s['turn'] = 1;
    $s['top'] = 8;
    $s['from'] = 0;
    $s['seats'][1]['cards'] = [0, 4, 13, 18, 23, 30, 35, 41, 50];
    $hand = new Hand($s);
    expect(fn () => $hand->play(0, 'draw', null))->toThrow(ValidationException::class);
    expect($hand->view(1)['phom']['canTake'])->toBeTrue()
        ->and($hand->view(2)['phom']['canTake'])->toBeFalse();
    $hand->play(1, 'take', null);
    expect($hand->view(1)['phom']['discardable'])->not->toContain(0, 4, 8);
    foreach ([4, 8, 33] as $bad) {
        expect(fn () => $hand->play(1, 'discard', $bad))->toThrow(ValidationException::class);
    }
    $hand->play(1, 'discard', 50);
    expect($hand->store()['turn'])->toBe(2);
    $s['top'] = 44;
    expect(fn () => (new Hand($s))->play(1, 'take', null))->toThrow(ValidationException::class);
});

test('Phỏm does not expose the stock, private draws or other cards to clients and bot inputs', function () {
    $this->freezeTime();
    $s = phomState();
    $s['turn'] = 1;
    $s['seats'][1]['cards'] = [0, 4, 13, 18, 23, 30, 35, 41, 50];
    $s['stock'] = [12, 20, 45];
    $a = new Hand($s);
    $a->play(1, 'draw', null);
    expect($a->view(1)['phom']['picked'])->toBe(45)
        ->and($a->view(0)['phom']['picked'])->toBeNull()
        ->and($a->view(0)['seats'][1]['cards'])->toBeNull()
        ->and($a->view(0)['phom']['stock'])->toBe(2);
    $s = $a->store();
    $s['stock'] = [1, 2];
    $s['seats'][2]['cards'] = range(20, 28);
    $b = new Hand($s);
    expect($a->computer())->toEqual($b->computer())->and($a->view(1))->toEqual($b->view(1));
});

test('Phỏm ranks by deadwood, earlier lay wins a tie and móm comes last', function () {
    $s = phomState();
    $s['laid'] = [1, 0, 2, 3];
    foreach ([0, 1, 2, 3] as $i) {
        $s['seats'][$i]['layout'] = ['melds' => $i === 3 ? [] : [[0, 4, 8]], 'score' => [9, 9, 18, 8][$i], 'sent' => [], 'dead' => [31]];
    }
    $hand = new Hand($s);
    $hand->finishDepartedTable();
    expect(array_column($hand->store()['seats'], 'place'))->toBe([2, 1, 3, 4])
        ->and($hand->settlement()['sources'][1])->toBe([0 => 100, 2 => 200, 3 => 400]);
    $s = $hand->store();
    $s['seats'][3]['layout']['melds'] = [[1, 5, 9]];
    $s['captures'][] = ['from' => 2, 'to' => 3, 'card' => 9, 'last' => true];
    $totals = Settlement::calculate($s);
    expect($totals['sources'][1])->toBe([0 => 100, 2 => 200, 3 => 300])
        ->and($totals['sources'][3])->toBe([2 => 100])
        ->and($totals['debits'])->toBe([100, 0, 300, 300])
        ->and(array_sum($totals['awards']))->toBe(array_sum($totals['debits']));
});

test('Phỏm ù costs five stakes per opponent and đền replaces all three charges including chốt', function (string $case) {
    $s = phomState();
    $s['seats'][0]['discards'] = $case === 'chot' ? [11, 13, 17, 8] : [1, 2, 8];
    $s['turn'] = 1;
    $s['top'] = 8;
    $s['from'] = 0;
    $s['seats'][1]['cards'] = [0, 4, 24, 25, 26, 36, 37, 38, 51];
    if ($case === 'three') {
        $s['seats'][1]['taken'] = [24, 36];
        foreach ([24, 36] as $card) {
            $s['captures'][] = ['from' => 0, 'to' => 1, 'card' => $card, 'last' => false];
        }
    }
    $hand = new Hand($s);
    $hand->play(1, 'take', null);
    expect($hand->store()['winner'])->toBe(1)->and($hand->store()['u'])->toBeTrue()
        ->and($hand->store()['liable'])->toBe($case === 'normal' ? null : 0)
        ->and($hand->settlement()['awards'])->toBe([0, 1500, 0, 0])
        ->and($hand->settlement()['debits'])->toBe($case === 'normal' ? [500, 0, 500, 500] : [1500, 0, 0, 0]);
})->with(['normal', 'chot', 'three']);

test('a complete Phỏm game charges only earned payments and balances the shared bot wallet once', function () {
    $admin = fundedSponsor();
    $player = User::factory()->create();
    $this->actingAs($player)->get(route('games.phom.play'))->assertInertia(fn (Assert $page) => $page->where('phom', true)->where('reserveMultiplier', 1));
    $this->postJson(route('games.phom.start'), ['mode' => 'computer', 'stake' => 10001])->assertUnprocessable();
    $game = $this->postJson(route('games.phom.start'), ['mode' => 'computer', 'stake' => 100])->assertOk()->assertJsonCount(4, 'game.seats')->json('game');
    expect(array_column(array_slice($game['seats'], 1), 'botId'))->toBe(array_slice(array_keys(GameBots::ROSTERS['phom']), 0, 3));
    if ($game['winner'] === null) {
        expect($player->refresh()->vietcoin_balance)->toBe(10000)->and($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE - 1500)
            ->and($game['seats'][1]['cards'])->toBeNull()->and($game['phom']['stock'])->toBe(15);
        $this->postJson(route('games.phom.act'), ['id' => $game['id'], 'version' => 0, 'action' => 'raise', 'amount' => 100])->assertUnprocessable();
        $this->postJson(route('games.lieng.act'), ['id' => $game['id'], 'version' => 0, 'action' => 'check'])->assertConflict();
    }
    $moves = 0;
    while ($game['winner'] === null) {
        expect(++$moves)->toBeLessThan(34);
        $body = ['id' => $game['id'], 'version' => $game['version']];
        if ($game['computerTurn']) {
            $body += ['action' => 'computer', 'batch' => true];
        } elseif ($game['phom']['canDraw']) {
            $body += ['action' => $game['phom']['canTake'] ? 'take' : 'draw'];
        } else {
            $body += ['action' => 'discard', 'card' => max($game['phom']['discardable'])];
        }
        $game = $this->postJson(route('games.phom.act'), $body)->assertOk()->json('game');
        $this->postJson(route('games.phom.act'), $body)->assertConflict();
    }
    expect($player->refresh()->vietcoin_balance)->toBe(10000 + $game['result']['net'])
        ->and(VietcoinEntry::where('game', 'phom')->whereIn('kind', ['hold', 'refund'])->count())->toBe(0)
        ->and(LiengWager::where('status', 'held')->count())->toBe(0)
        ->and(VietcoinEntry::where('game', '!=', 'phom')->count())->toBe(0)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    $this->assertDatabaseCount('bot_performances', 3);
    $this->postJson(route('games.phom.leave'), ['id' => $game['id'], 'version' => $game['version']])->assertNoContent();
    expect($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE - $game['result']['net']);
    $this->travel(15)->seconds();
    $this->postJson(route('games.phom.next'), ['id' => $game['id'], 'version' => $game['version']])->assertConflict();
});

test('four real wallets are credited separately for each payer and cannot settle twice', function () {
    $users = User::factory()->count(4)->create();
    $s = phomState();
    foreach ($users as $i => $user) {
        $s['seats'][$i]['id'] = $user->id;
        $s['seats'][$i]['layout'] = ['melds' => [[0, 4, 8]], 'dead' => [9], 'score' => 10 + $i, 'sent' => []];
    }
    $s['captures'][] = ['from' => 2, 'to' => 3, 'card' => 9, 'last' => true];
    $hand = new Hand($s);
    $wallet = app(Vietcoin::class);
    DB::transaction(function () use ($wallet, $hand, $users) {
        expect($wallet->holdLieng($hand, $users->modelKeys()))->toBeTrue();
        $hand->finishDepartedTable();
        $wallet->finishLieng($hand);
        $wallet->finishLieng($hand);
    });
    expect(User::orderBy('id')->pluck('vietcoin_balance')->all())->toBe([10600, 9900, 9700, 9800])
        ->and(VietcoinEntry::where('kind', 'win')->where('user_id', $users[0]->id)->get()->pluck('counterparty.userId')->all())->toEqualCanonicalizing(array_slice($users->modelKeys(), 1))
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
});

test('online Phỏm requires login, isolates rooms, checks capacity, reconnects and enforces the clock', function () {
    $this->get(route('games.phom.rooms.index'))->assertRedirect();
    $a = User::factory()->create();
    $b = User::factory()->create();
    $room = $this->actingAs($a)->postJson(route('games.phom.rooms.create'), ['name' => 'Bàn thử', 'public' => true, 'stake' => 100])->assertCreated()->json();
    $code = $room['code'];
    $url = fn (string $action) => route('games.phom.rooms.'.$action, $code);
    $this->postJson($url('bots'), ['count' => 4])->assertUnprocessable();
    $this->actingAs($b)->postJson(route('games.lieng.rooms.join'), ['code' => $code, 'stake' => 100])->assertNotFound();
    $this->postJson(route('games.phom.rooms.join'), ['code' => $code, 'stake' => 100])->assertOk();
    foreach ([$a, $b] as $user) {
        $this->actingAs($user)->postJson($url('ready'), ['ready' => true, 'stake' => 100])->assertOk();
    }
    $game = $this->actingAs($a)->postJson($url('deal'))->assertOk()->json('game');
    $this->actingAs($b)->get($url('show'))->assertInertia(fn (Assert $page) => $page->where('phom', true)->where('game.id', $game['id'])->where('game.viewer', 1));
    if ($game['winner'] === null) {
        $this->actingAs($game['turn'] === 0 ? $b : $a)->postJson($url('move'), ['action' => 'draw', 'id' => $game['id'], 'version' => 0])->assertUnprocessable();
        $this->travel(26)->seconds();
        $this->postJson($url('sync'))->assertOk()->assertJsonPath('game.version', 1);
    }
    $this->actingAs($a)->postJson($url('leave'))->assertSuccessful();
    $this->actingAs($b)->postJson($url('leave'))->assertSuccessful();
    $this->assertDatabaseCount('lieng_rooms', 0);
    expect(LiengWager::where('status', 'held')->count())->toBe(0)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
});

test('Phỏm funding fails atomically when the admin cannot cover all three bots', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $player = User::factory()->create();
    $this->actingAs($player)->postJson(route('games.phom.start'), ['mode' => 'computer', 'stake' => 223])
        ->assertUnprocessable()->assertJsonValidationErrors('stake');
    expect($admin->refresh()->vietcoin_balance)->toBe(10000)
        ->and($player->refresh()->vietcoin_balance)->toBe(10000);
    $this->assertDatabaseCount('lieng_wagers', 0);
    $this->assertDatabaseCount('vietcoin_entries', 0);
});

test('an expired human-only Phỏm table preserves completed transfers and charges no final ranking', function (bool $chot) {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $code = $this->actingAs($a)->postJson(route('games.phom.rooms.create'), ['name' => 'Phòng kết nối', 'public' => true, 'stake' => 100])->json('code');
    $this->actingAs($b)->postJson(route('games.phom.rooms.join'), ['code' => $code, 'stake' => 100])->assertOk();
    $room = LiengRoom::where('code', $code)->firstOrFail();
    $state = phomState();
    $state['seats'] = array_slice($state['seats'], 0, 2);
    $state['seats'][0]['id'] = $a->id;
    $state['seats'][1]['id'] = $b->id;
    if ($chot) {
        $state['captures'][] = ['from' => 0, 'to' => 1, 'card' => 8, 'last' => true];
    }
    $hand = new Hand($state);
    DB::transaction(function () use ($a, $b, $hand, $room) {
        expect(app(Vietcoin::class)->holdLieng($hand, [$a->id, $b->id], $room->id))->toBeTrue();
        app(Rooms::class)->saveHand($room, $hand);
    });
    $this->travel(91)->seconds();
    DB::transaction(fn () => app(Rooms::class)->tick($room->fresh()));
    $this->assertDatabaseCount('lieng_rooms', 0);
    expect($a->refresh()->vietcoin_balance)->toBe($chot ? 9900 : 10000)
        ->and($b->refresh()->vietcoin_balance)->toBe($chot ? 10100 : 10000)
        ->and(LiengWager::where('status', 'held')->count())->toBe(0)
        ->and(VietcoinEntry::count())->toBe($chot ? 2 : 0)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
})->with([true, false]);

test('Phỏm resets a new round after the result timer and scopes sessions independently', function () {
    $game = $this->postJson(route('games.phom.start'), ['mode' => 'computer', 'stake' => 0])->assertOk()->json('game');
    $this->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => 0])->assertOk();
    $hand = new Hand(session('phom.hand'));
    $hand->finishDepartedTable();
    $s = $hand->store();
    $this->withSession(['phom.hand' => $s]);
    $body = ['id' => $game['id'], 'version' => $s['version']];
    $this->postJson(route('games.phom.next'), $body)->assertConflict();
    $this->travel(13)->seconds();
    $next = $this->postJson(route('games.phom.next'), $body)->assertOk()->json('game');
    expect($next['id'])->not->toBe($s['id'])->and($next['dealer'])->toBe(1)
        ->and($next['phom']['stock'])->toBe(15)
        ->and(session('lieng.hand')['seats'])->toHaveCount(6);
});

test('a live chốt posts to both wallets once, survives reconnect and counts towards đền ù', function (bool $immediate) {
    $players = User::factory()->count(4)->create();
    $state = phomState();
    foreach ($players as $i => $user) {
        $state['seats'][$i]['id'] = $user->id;
    }
    $state['turn'] = 1;
    $state['top'] = 8;
    $state['from'] = 0;
    $state['seats'][0]['discards'] = [11, 13, 17, 8];
    $state['seats'][1]['cards'] = $immediate ? [0, 4, 24, 25, 26, 36, 37, 38, 51] : [0, 4, 13, 18, 23, 30, 35, 41, 50];
    $hand = new Hand($state);
    $wallet = app(Vietcoin::class);
    DB::transaction(function () use ($players, $hand, $wallet) {
        expect($wallet->holdLieng($hand, $players->modelKeys()))->toBeTrue();
    });
    expect(VietcoinEntry::count())->toBe(0)
        ->and(LiengWager::sum('reserved'))->toBe(0)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    DB::transaction(function () use ($hand, $wallet) {
        $wallet->playLieng($hand, 1, 'take', null);
        $wallet->syncPhom($hand);
    });
    if (! $immediate) {
        expect($hand->nextAt())->toBeNull()
            ->and(User::orderBy('id')->pluck('vietcoin_balance')->all())->toBe([9900, 10100, 10000, 10000])
            ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
        $hand = new Hand($hand->store());
        DB::transaction(fn () => $wallet->syncPhom($hand));
        expect(VietcoinEntry::count())->toBe(2)
            ->and($hand->view(1)['phom']['payments'][0]['amount'])->toBe(100);
        $s = $hand->store();
        $s['seats'][1]['cards'] = [0, 4, 8, 24, 25, 26, 36, 37, 38, 51];
        $hand = new Hand($s);
        $hand->play(1, 'discard', 51);
    }
    DB::transaction(function () use ($hand, $wallet) {
        $wallet->finishLieng($hand);
        $wallet->finishLieng($hand);
    });
    expect($hand->view(1)['result']['net'])->toBe(1500)
        ->and(array_column($hand->view(1)['phom']['payments'], 'amount'))->toBe([100, 1400])
        ->and(User::orderBy('id')->pluck('vietcoin_balance')->all())->toBe([8500, 11500, 10000, 10000])
        ->and((int) VietcoinEntry::where('kind', 'phom_loss')->sum('delta'))->toBe(-1500)
        ->and((int) VietcoinEntry::where('kind', 'win')->sum('delta'))->toBe(1500)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
})->with([true, false]);

test('Phỏm needs only one stake to enter and caps the actual debit without creating debt or money', function () {
    [$loser, $winner] = User::factory()->count(2)->create();
    $s = phomState();
    $s['stake'] = 8000;
    $s['seats'] = array_slice($s['seats'], 0, 2);
    $s['seats'][0]['id'] = $loser->id;
    $s['seats'][1]['id'] = $winner->id;
    $hand = new Hand($s);
    $wallet = app(Vietcoin::class);
    DB::transaction(function () use ($wallet, $hand, $loser, $winner) {
        expect($wallet->holdLieng($hand, [$loser->id, $winner->id]))->toBeTrue();
        expect($loser->refresh()->vietcoin_balance)->toBe(10000);
        $hand->leave(0);
        $wallet->finishLieng($hand);
    });
    expect($loser->refresh()->vietcoin_balance)->toBe(0)
        ->and($winner->refresh()->vietcoin_balance)->toBe(20000)
        ->and($hand->view(0)['result']['net'])->toBe(-10000)
        ->and($hand->view(1)['phom']['payments'][0])->toMatchArray(['amount' => 10000, 'due' => 32000])
        ->and(DB::table('lieng_loans')->count())->toBe(0)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
});

test('the accountant pays chốt during a bot hand and uses only the original five-ante grant', function (bool $botPays) {
    $admin = fundedSponsor();
    $human = User::factory()->create();
    $s = phomState();
    $s['mode'] = 'computer';
    $s['seats'] = array_slice($s['seats'], 0, 2);
    $s['seats'][0]['id'] = $human->id;
    $s['seats'][1] = GameBots::liengSeats(1, 'phom')[0] + $s['seats'][1];
    $payer = (int) $botPays;
    $other = 1 - $payer;
    $hand = new Hand($s);
    $wallet = app(Vietcoin::class);
    DB::transaction(function () use ($wallet, $hand, $human) {
        expect($wallet->holdLieng($hand, [$human->id]))->toBeTrue();
    });
    $s = $hand->store();
    $s['captures'][] = ['from' => $payer, 'to' => $other, 'card' => 8, 'last' => true];
    $hand = new Hand($s);
    DB::transaction(fn () => $wallet->syncPhom($hand));
    expect($human->refresh()->vietcoin_balance)->toBe($botPays ? 10100 : 9900)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    $hand->leave($payer);
    DB::transaction(fn () => $wallet->finishLieng($hand));
    VietcoinAccountant::collectBots($s['id']);
    expect($human->refresh()->vietcoin_balance)->toBe($botPays ? 10500 : 9500)
        ->and($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE + ($botPays ? -500 : 500))
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
})->with([true, false]);

test('pre-update Phỏm hands return the unused deposit and never charge it a second time', function () {
    $players = User::factory()->count(2)->create();
    $s = phomState();
    unset($s['posted']);
    $s['seats'] = array_slice($s['seats'], 0, 2);
    DB::transaction(function () use ($players, $s) {
        foreach ($players as $i => $player) {
            $s['seats'][$i]['id'] = $player->id;
            $s['seats'][$i]['paid'] = 1500;
            LiengWager::create(['game' => 'phom', 'match_id' => $s['id'], 'reserved' => 1500, 'user_id' => $player->id]);
            VietcoinAccountant::post($player, "hold:{$s['id']}:{$player->id}", 'hold', 'phom', -1500);
        }
        $hand = new Hand($s);
        $hand->leave(0);
        $wallet = app(Vietcoin::class);
        $wallet->finishLieng($hand);
        $wallet->finishLieng($hand);
        expect($hand->view(0)['result']['net'])->toBe(-400);
    });
    expect(User::orderBy('id')->pluck('vietcoin_balance')->all())->toBe([9600, 10400])
        ->and(VietcoinEntry::where('kind', 'phom_loss')->count())->toBe(0)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
});

test('a Phỏm bot can pay only its five stakes on đền and its replacement does not displace solvent seats', function () {
    $admin = fundedSponsor();
    $player = User::factory()->create();
    $s = phomState();
    $s['seats'][0]['id'] = $player->id;
    $bots = GameBots::liengSeats(3, 'phom');
    foreach ($bots as $index => $bot) {
        $s['seats'][$index + 1] = $bot + $s['seats'][$index + 1];
    }
    $hand = new Hand($s);
    $wallet = app(Vietcoin::class);
    DB::transaction(fn () => $wallet->holdLieng($hand, [$player->id]));
    $s['captures'][] = ['from' => 1, 'to' => 0, 'card' => 13, 'last' => true];
    $hand = new Hand($s);
    DB::transaction(fn () => $wallet->syncPhom($hand));
    $final = $hand->store();
    $final['u'] = true;
    $final['liable'] = 1;
    $final['winner'] = 0;
    $final['nextAt'] = now()->getTimestamp() + 12;
    $hand = new Hand($final);
    DB::transaction(fn () => $wallet->finishLieng($hand));
    DB::transaction(fn () => $wallet->finishLieng($hand));
    $seats = VietcoinAccountant::cardSeats(3, 'phom', 100, $s['id'], array_column($bots, 'botId'));
    expect(array_column($hand->settlement()['payments'], 'amount'))->toBe([100, 400])
        ->and($hand->settlement()['payments'][1]['due'])->toBe(1400)
        ->and($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE - 1500)
        ->and($player->refresh()->vietcoin_balance)->toBe(10500)
        ->and($seats[0]['botId'])->not->toBe($bots[0]['botId'])
        ->and(array_slice($seats, 1))->toBe(array_slice($bots, 1))
        ->and(DB::table('bot_entries')->where('kind', 'bot_grant')->count())->toBe(3);
    VietcoinAccountant::collectBots($s['id']);
    expect($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE - 500)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

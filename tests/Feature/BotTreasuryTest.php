<?php

use App\Arcade\BotPerformance;
use App\Arcade\GameBots;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Lieng\Hand;
use App\Models\User;
use App\Models\VietcoinAccount;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

function treasuryPlayer(): User
{
    $user = User::factory()->create(['vietcoin_balance' => 0]);
    VietcoinAccountant::post($user, 'welcome:'.$user->id, 'welcome', null, Vietcoin::OPENING_BALANCE);

    return $user;
}

function fundedHand(User $player, int $stake, ?string $previous = null): Hand
{
    $hand = Hand::deal([['id' => $player->id, 'name' => $player->name, 'bot' => false], ...GameBots::liengSeats(1)], 'computer', $stake, 0, walletBetting: true, balanced: true);
    DB::transaction(fn () => expect(app(Vietcoin::class)->holdLieng($hand, [$player->id], previous: $previous))->toBeTrue());

    return $hand;
}

test('a grant is shared across hands, late exits are ignored and the scheduler sweeps principal and net profit just once', function () {
    $admin = fundedSponsor();
    $player = treasuryPlayer();
    $wallet = app(Vietcoin::class);
    $hand = fundedHand($player, 100);
    $first = $hand->store()['id'];
    $hand->play(0, 'fold');
    $wallet->finishLieng($hand);
    $this->assertDatabaseHas('bot_funds', ['match_id' => $first, 'balance' => 600, 'held' => 0]);
    expect(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    $next = fundedHand($player, 100, $first);
    $second = $next->store()['id'];
    $wallet->exitSolo($player->id, $first);
    $this->assertDatabaseCount('bot_funds', 1);
    $this->assertDatabaseHas('bot_funds', ['match_id' => $second, 'balance' => 300, 'held' => 300, 'collect_requested' => false]);
    $next->play(0, 'fold');
    $wallet->finishLieng($next);
    $this->travel(4)->minutes();
    VietcoinAccountant::collectExpired();
    expect($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE - 500);
    $this->travel(2)->minutes();
    VietcoinAccountant::collectExpired();
    VietcoinAccountant::collectExpired();
    $wallet->exitSolo($player->id, $second);
    expect($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE + 200)
        ->and(DB::table('vietcoin_entries')->where('user_id', $admin->id)->orderBy('id')->pluck('delta')->all())
        ->toBe([Vietcoin::ADMIN_OPENING_BALANCE, -500, 500, 200])
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

test('admin sees profits and losses separately across tables of one bot and after collection', function () {
    $admin = fundedSponsor();
    $winner = treasuryPlayer();
    $loser = treasuryPlayer();
    $wallet = app(Vietcoin::class);
    $a = fundedHand($loser, 100);
    $b = fundedHand($winner, 80);
    $this->actingAs($admin);
    $check = function (int $openProfit, int $openLoss, int $profit, int $loss, int $held) {
        $this->get(route('admin.index'))->assertInertia(fn (Assert $p) => $p
            ->where('stats.reserved', $held)->where('audit.total', 0)
            ->where('stats.openProfit', $openProfit)->where('stats.openLoss', $openLoss)
            ->where('stats.profit', $profit)->where('stats.loss', $loss)
            ->where('stats.bots', function ($bots) use ($openProfit, $openLoss, $profit, $loss) {
                $bot = $bots->firstWhere('id', 'lieng-1');

                return $bot['openProfit'] === $openProfit && $bot['openLoss'] === $openLoss
                    && $bot['profit'] === $profit && $bot['loss'] === $loss;
            }));
    };
    $check(0, 0, 0, 0, 540);
    $a->play(0, 'fold');
    $b->leave(1);
    $wallet->finishLieng($a);
    $wallet->finishLieng($b);
    $check(100, 80, 0, 0, 0);

    // Reusing funds and topping up the losing table cannot change its result.
    $next = fundedHand($winner, 80, $b->store()['id']);
    $check(100, 80, 0, 0, 240);
    $next->leave(1);
    $wallet->finishLieng($next);
    VietcoinAccountant::collectBots($a->store()['id']);
    $check(0, 160, 100, 0, 0);
    VietcoinAccountant::collectBots($next->store()['id']);
    $check(0, 0, 100, 160, 0);
    expect($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE - 60);
});

test('all tables of a bot share one limit which follows performance without changing the stack rule', function () {
    $admin = User::factory()->create(['is_admin' => true, 'vietcoin_balance' => 60000]);
    $a = User::factory()->create();
    $b = User::factory()->create();
    fundedHand($a, 100);
    expect(fn () => fundedHand($b, 101))->toThrow(ValidationException::class);
    expect($admin->refresh()->vietcoin_balance)->toBe(59500)
        ->and($b->refresh()->vietcoin_balance)->toBe(10000);
    $this->assertDatabaseCount('bot_funds', 1);
    for ($i = 0; $i < 10; $i++) {
        BotPerformance::record(['lieng-1' => 1], 2);
    }
    fundedHand($b, 380);
    $this->assertDatabaseHas('bot_entries', ['kind' => 'lock', 'held_after' => 1140, 'limit_bps' => 400, 'credit_limit' => 1900]);
    expect(VietcoinAccountant::funding($admin->refresh())['exposure']['lieng-1'])->toBe(2400);
    expect(fn () => fundedHand($a, 1))->toThrow(ValidationException::class);
    expect(array_map(VietcoinAccountant::rate(...), ['Cần cải thiện', 'Đang đánh giá', 'Ổn định', 'Giỏi', 'Cao thủ']))->toBe([50, 100, 100, 200, 400]);
});

test('an active departure waits for the hand and the ledger pairs each individual grant and recovery', function () {
    $admin = fundedSponsor();
    $player = treasuryPlayer();
    $other = treasuryPlayer();
    $hand = fundedHand($player, 100);
    $match = $hand->store()['id'];
    $this->actingAs($other)->postJson(route('vietcoin.exit-solo'), ['id' => $match])->assertNoContent();
    $this->assertDatabaseHas('bot_funds', ['match_id' => $match, 'held' => 300, 'collect_requested' => false]);
    VietcoinAccountant::collectBots($match);
    $this->assertDatabaseHas('bot_funds', ['match_id' => $match, 'held' => 300, 'collect_requested' => true]);
    $hand->play(0, 'fold');
    app(Vietcoin::class)->finishLieng($hand);
    expect($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE + 100);
    $this->get(route('admin.journal'))->assertForbidden();
    $this->actingAs($admin)->get(route('admin.journal', ['q' => $match, 'kind' => 'bot_grant']))->assertOk()->assertInertia(fn (Assert $page) => $page->component('admin-journal')
        ->has('entries', 2)->where('entries.0.book', 'bot')->where('entries.0.delta', 500)
        ->where('entries.1.book', 'wallet')->where('entries.1.delta', -500));
    $this->get(route('admin.journal', ['q' => 'lieng-1', 'book' => 'bot', 'game' => 'lieng', 'kind' => 'receipt']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('entries', 1)->where('entries.0.party_id', (string) $player->id)->where('entries.0.delta', 100));
    $name = GameBots::ROSTERS['lieng']['lieng-1'];
    $this->get(route('admin.journal', ['q' => $name, 'book' => 'bot', 'kind' => 'bot_profit']))->assertInertia(fn (Assert $page) => $page
        ->where('botNames.lieng-1', $name)->has('entries', 1)->where('entries.0.delta', -100));
    expect(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

test('each paid game has complete double entry bookkeeping through a full session', function (string $game) {
    fundedSponsor();
    $player = treasuryPlayer();
    $id = $this->actingAs($player)->postJson(route("games.$game.start"), ['mode' => 'computer', 'color' => 'w', 'stake' => 1000])->assertOk()->json('game.id');
    $this->postJson(route('vietcoin.exit-solo'), ['id' => $id])->assertNoContent();
    expect(DB::table('bot_funds')->whereNull('closed_at')->count())->toBe(0)
        ->and(DB::table('users')->sum('vietcoin_balance'))->toEqual(Vietcoin::OPENING_BALANCE + Vietcoin::ADMIN_OPENING_BALANCE)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
})->with(['pool', 'xiangqi', 'chess', 'lieng', 'phom']);

test('the accountant refuses unpaired debits, changed grants and unjournaled balances', function () {
    $admin = fundedSponsor();
    $player = treasuryPlayer();
    $id = fundedHand($player, 100)->store()['id'];
    expect(fn () => VietcoinAccountant::post($admin, "bot_grant:{$id}:lieng-1", 'bot_grant', 'lieng', -100,
        counterparty: ['userId' => null, 'accountNumber' => null, 'name' => 'Máy', 'botId' => 'lieng-1']))->toThrow(LogicException::class);
    expect(fn () => DB::transaction(fn () => DB::table('bot_entries')->where('kind', 'bot_grant')->delete()))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(function () {
        DB::table('bot_funds')->increment('balance');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }))->toThrow(QueryException::class);
    expect(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
});

test('a transfer remains traceable by reference after the player closes their profile', function () {
    $admin = fundedSponsor();
    $player = treasuryPlayer();
    $transfer = app(Vietcoin::class)->transfer($admin, (string) Str::uuid(), VietcoinAccount::numberFor($player->id), 200, 'Test')['transfer'];
    // The transfer commits independently of a later profile closure.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $player->delete();
    $this->actingAs($admin)->get(route('admin.journal', ['q' => 'VC-'.strtoupper($transfer->id)]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('entries', 2)->where('entries.0.owner', 'Tài khoản đã đóng')->where('entries.0.user_id', $player->id)
        ->where('entries.0.delta', 200)->where('entries.1.delta', -200));
    expect(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

test('changing the stake opens a new five-ante fund and a switch to practice sweeps the remaining balance', function () {
    $admin = fundedSponsor();
    $player = treasuryPlayer();
    $wallet = app(Vietcoin::class);
    $hand = fundedHand($player, 100);
    $hand->play(0, 'fold');
    $wallet->finishLieng($hand);
    $next = fundedHand($player, 200, $hand->store()['id']);
    expect(DB::table('bot_entries')->where('kind', 'bot_grant')->orderBy('id')->pluck('delta')->all())->toBe([500, 1000]);
    $next->play(0, 'fold');
    $wallet->finishLieng($next);
    fundedHand($player, 0, $next->store()['id']);
    expect($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE + 300)
        ->and(DB::table('bot_funds')->whereNull('closed_at')->count())->toBe(0)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

test('leaving an online card room closes all bot accounts and conserves funds', function (string $game) {
    fundedSponsor();
    $host = treasuryPlayer();
    $route = "games.$game.rooms.";
    $code = $this->actingAs($host)->postJson(route($route.'create'), ['name' => 'Bàn thử', 'public' => false, 'stake' => 100])->assertCreated()->json('code');
    $this->postJson(route($route.'bots', $code), ['count' => 2])->assertOk();
    $this->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    $this->postJson(route($route.'deal', $code))->assertOk();
    $this->assertDatabaseCount('bot_funds', 2);
    $this->postJson(route($route.'leave', $code))->assertNoContent();
    expect(DB::table('bot_funds')->whereNull('closed_at')->count())->toBe(0)
        ->and(DB::table('users')->sum('vietcoin_balance'))->toEqual(Vietcoin::OPENING_BALANCE + Vietcoin::ADMIN_OPENING_BALANCE)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
})->with(['lieng', 'phom']);

test('wallet Liêng uses the full funded balance, replaces a broke seat between hands and returns each coin once', function () {
    $admin = fundedSponsor();
    $player = treasuryPlayer();
    $wallet = app(Vietcoin::class);
    $deal = function (?string $previous = null) use ($player, $wallet) {
        $hand = Hand::deal([['id' => $player->id, 'name' => 'A', 'bot' => false], ...VietcoinAccountant::cardSeats(1, 'lieng', 100, $previous, ['lieng-1'])], 'computer', 100, 1, walletBetting: true);
        DB::transaction(fn () => $wallet->holdLieng($hand, [$player->id], previous: $previous));

        return $hand;
    };
    $first = $deal();
    $first->play(1, 'raise', 350, [$player->id => 5000]);
    $first->play(0, 'fold');
    $wallet->finishLieng($first);
    $next = $deal($first->store()['id']);
    $state = $next->store();
    $state['seats'][0]['cards'] = [48, 49, 50];
    $state['seats'][1]['cards'] = [0, 5, 10];
    $next = new Hand($state);
    $this->assertDatabaseHas('bot_funds', ['held' => 600, 'granted' => 500, 'balance' => 0]);
    expect($next->actions([$player->id => 5000])['all-in'])->toBe(500);
    expect(fn () => $next->play(1, 'raise', 501, [$player->id => 5000]))->toThrow(ValidationException::class);
    $next->play(1, 'all-in', 500, [$player->id => 5000]);
    DB::transaction(function () use ($wallet, $next) {
        $wallet->playLieng($next, 0, 'call', 500);
        $wallet->finishLieng($next);
    });
    $this->assertDatabaseCount('bot_funds', 1);
    $this->assertDatabaseHas('bot_funds', ['balance' => 0, 'held' => 0]);
    $third = $deal($state['id']);
    $this->assertDatabaseHas('bot_funds', ['granted' => 500, 'held' => 500, 'balance' => 0]);
    expect($third->store()['seats'][1]['botId'])->not->toBe($state['seats'][1]['botId']);
    $this->assertDatabaseCount('bot_funds', 2);
    expect(DB::table('bot_funds')->whereNull('closed_at')->count())->toBe(1);
    $third->play(1, 'fold');
    $wallet->finishLieng($third);
    VietcoinAccountant::collectBots($third->store()['id']);
    expect($admin->refresh()->vietcoin_balance)->toBe(Vietcoin::ADMIN_OPENING_BALANCE - 600)
        ->and($player->refresh()->vietcoin_balance)->toBe(Vietcoin::OPENING_BALANCE + 600)
        ->and(app(VietcoinAccountant::class)->audit()['findings'])->toBe([]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

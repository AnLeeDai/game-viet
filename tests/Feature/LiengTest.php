<?php

use App\Arcade\Vietcoin;
use App\Lieng\Cards;
use App\Lieng\Hand;
use App\Lieng\Loans;
use App\Lieng\Rooms;
use App\Models\LiengRoom;
use App\Models\LiengWager;
use App\Models\User;
use App\Models\VietcoinAccount;
use App\Models\VietcoinEntry;
use App\Pool\PoolMatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    User::factory()->create(['is_admin' => true, 'vietcoin_balance' => Vietcoin::ADMIN_OPENING_BALANCE]);
});

test('Liêng scores sáp, both ace straights, portraits and point hands in order', function () {
    $card = fn (int $rank, int $suit = 0): int => ($rank - 2) * 4 + $suit;
    $sap = [$card(2), $card(2, 1), $card(2, 2)];
    $high = [$card(14), $card(13), $card(12)];
    $low = [$card(14), $card(2), $card(3)];
    $portraits = [$card(11), $card(11, 1), $card(13)];
    $points = [$card(14), $card(8), $card(10)];
    expect(Cards::rank($sap) > Cards::rank($high))->toBeTrue()
        ->and(Cards::rank($high) > Cards::rank($low))->toBeTrue()
        ->and(Cards::rank($low) > Cards::rank($portraits))->toBeTrue()
        ->and(Cards::rank($portraits) > Cards::rank($points))->toBeTrue()
        ->and(Cards::label($points))->toBe('9 điểm');
});

test('solo Liêng deals unique hidden cards to five computer players and enforces turns', function () {
    $this->get(route('games.lieng.play'))->assertInertia(fn (Assert $page) => $page->component('lieng')->where('game', null));
    $game = $this->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => 0])
        ->assertOk()->assertJsonCount(6, 'game.seats')->assertJsonCount(3, 'game.seats.0.cards')
        ->assertJsonPath('game.seats.1.cards', null)->assertJsonPath('game.seats.5.cards', null)
        ->assertJsonPath('game.pot', 6)->json('game');
    $seats = session('lieng.hand')['seats'];
    expect(array_unique(array_merge(...array_column($seats, 'cards'))))->toHaveCount(18)
        ->and(array_column($seats, 'bot'))->toBe([false, true, true, true, true, true]);
    $this->postJson(route('games.lieng.act'), ['id' => $game['id'], 'version' => 0, 'action' => 'computer'])
        ->assertUnprocessable();
    $this->postJson(route('games.lieng.act'), ['id' => $game['id'], 'version' => 0, 'action' => 'check'])
        ->assertOk()->assertJsonPath('game.turn', 1)->assertJsonPath('game.deadline', null)
        ->assertJsonPath('game.lastMove', ['seat' => 0, 'action' => 'check']);
    $this->postJson(route('games.lieng.act'), ['id' => $game['id'], 'version' => 1, 'action' => 'computer'])
        ->assertOk()->assertJsonPath('game.turn', 2)->assertJsonPath('game.seats.1.cards', null);
    $this->postJson(route('games.lieng.act'), ['id' => $game['id'], 'version' => 1, 'action' => 'computer'])
        ->assertConflict()->assertJsonPath('game.version', 2);
});

test('solo Liêng batches consecutive bot turns without revealing cards or replaying a wager', function (int $stake) {
    if ($stake > 0) {
        $this->actingAs(User::factory()->create());
    }
    $id = $this->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => $stake])
        ->assertOk()->json('game.id');
    $url = route('games.lieng.act');
    $this->postJson($url, ['id' => $id, 'version' => 0, 'action' => 'check'])->assertOk();
    $batch = ['id' => $id, 'version' => 1, 'action' => 'computer', 'batch' => true];
    $reply = $this->postJson($url, $batch)->assertOk()->assertJsonPath('game.version', 6)
        ->assertJsonPath('game.computerTurn', false)->assertJsonCount(4, 'frames');
    foreach ($reply->json('frames') as $index => $frame) {
        expect($frame['version'])->toBe($index + 2)
            ->and($frame['computerTurn'])->toBeTrue()
            ->and($frame['actions'])->toBe([])
            ->and($frame['seats'][0]['cards'])->toHaveCount(3);
        foreach (array_slice($frame['seats'], 1) as $bot) {
            expect($bot['cards'])->toBeNull()->and($bot['rank'])->toBeNull();
        }
    }
    $entries = VietcoinEntry::count();
    $this->postJson($url, $batch)->assertConflict()->assertJsonPath('game.version', 6);
    expect(VietcoinEntry::count())->toBe($entries);
})->with([0, 100]);

test('Liêng rejects pass and play and discards its old session state', function () {
    $this->postJson(route('games.lieng.start'), ['mode' => 'local', 'stake' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('mode');
    $game = $this->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => 0])
        ->assertOk()->json('game');
    $this->postJson(route('games.lieng.act'), ['id' => $game['id'], 'version' => 0, 'action' => 'peek'])
        ->assertUnprocessable()->assertJsonValidationErrors('action');
    $old = session('lieng.hand');
    $old['mode'] = 'local';
    $this->withSession(['lieng.hand' => $old])->get(route('games.lieng.play'))
        ->assertInertia(fn (Assert $page) => $page->component('lieng')->where('game', null))
        ->assertSessionMissing('lieng.hand');
});

test('Liêng skips unchanged polls only for the same member while no timers or actions are due', function () {
    $this->freezeTime();
    [$host, $guest, $other] = User::factory()->count(3)->create();
    $route = 'games.lieng.rooms.';
    $code = $this->actingAs($host)->postJson(route($route.'create'), [
        'name' => 'Đồng bộ', 'public' => true, 'stake' => 100,
    ])->assertCreated()->json('code');
    $this->actingAs($guest)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    foreach ([$guest, $host] as $user) {
        $this->actingAs($user)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    }
    $game = $this->postJson(route($route.'deal', $code))->assertOk()->json('game');
    $viewer = $game['turn'] === 0 ? $guest : $host;
    $actor = $game['turn'] === 0 ? $host : $guest;
    $url = route($route.'sync', $code);
    $revision = $this->actingAs($viewer)->postJson($url)->assertOk()->json('room.revision');
    expect($revision)->toBeString();
    $poll = ['revision' => $revision];
    DB::enableQueryLog();
    $this->postJson($url, $poll)->assertNoContent();
    $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
    DB::disableQueryLog();
    expect(strtolower($queries))->not->toContain('for update', 'lieng_wagers', 'teams');
    $this->actingAs($other)->postJson($url, $poll)->assertForbidden();
    $this->actingAs($actor)->postJson($url, $poll)->assertOk()->assertJsonPath('room.revision', null);
    $this->travel(3)->seconds();
    $this->actingAs($viewer)->postJson($url, $poll)->assertOk()->assertJsonPath('game.version', 0);
    $this->travel(Hand::TURN_SECONDS - 4)->seconds();
    $this->postJson($url, $poll)->assertOk();
    $this->travel(1)->second();
    $this->postJson($url, $poll)->assertOk()->assertJsonPath('game.version', 1);
});

test('a six-seat Liêng room keeps hands private and deals the next hand at the same stake', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    $this->get(route($route.'index'))->assertRedirect(route('login'));
    $users = User::factory()->count(7)->create();
    $host = $users[0];
    $code = $this->actingAs($host)->postJson(route($route.'create'), ['name' => 'Bàn sáu người', 'public' => true, 'stake' => 100])
        ->assertCreated()->assertJsonPath('capacity', 6)->json('code');

    $this->get(route($route.'index'))->assertInertia(fn (Assert $page) => $page->component('lieng-rooms')->where('mine.0.code', $code));
    foreach ($users->slice(1, 5) as $user) {
        $this->actingAs($user)->postJson(route($route.'join'), ['code' => $code, 'preview' => true])
            ->assertConflict()->assertJsonPath('confirmStake.stake', 100);
        $this->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    }
    $this->actingAs($users[6])->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertUnprocessable();
    $this->postJson(route($route.'sync', $code))->assertForbidden();
    $this->actingAs($host)->postJson(route($route.'deal', $code))->assertUnprocessable();
    foreach ($users->take(6) as $user) {
        $this->actingAs($user)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    }
    $game = $this->actingAs($host)->postJson(route($route.'deal', $code))->assertOk()
        ->assertJsonPath('room.status', 'playing')->assertJsonPath('walletBalance', 9900)
        ->assertJsonPath('game.pot', 600)->assertJsonCount(3, 'game.seats.0.cards')
        ->assertJsonPath('game.seats.1.cards', null)->assertJsonPath('game.turnSeconds', 20)->json('game');
    expect($game['deadline'] - intdiv($game['serverTime'], 1000))->toBeGreaterThanOrEqual(19);
    $this->actingAs($users[1])->postJson(route($route.'sync', $code))->assertOk()
        ->assertJsonPath('game.seats.0.cards', null)->assertJsonCount(3, 'game.seats.1.cards');
    $winner = $game['turn'];
    $game = $this->actingAs($users[$winner])->postJson(route($route.'move', $code), [
        'id' => $game['id'], 'version' => $game['version'], 'action' => 'raise',
    ])->assertOk()->json('game');

    for ($i = 0; $i < 5; $i++) {
        $game = $this->actingAs($users[$game['turn']])->postJson(route($route.'move', $code), [
            'id' => $game['id'], 'version' => $game['version'], 'action' => 'fold',
        ])->assertOk()->json('game');
    }
    expect($game['winner'])->toBe($winner)->and($game['showdown'])->toBeFalse();
    expect($users[$winner]->refresh()->vietcoin_balance)->toBe(10500);
    foreach ($users->take(6) as $index => $user) {
        if ($index !== $winner) {
            expect($user->refresh()->vietcoin_balance)->toBe(9900);
        }
    }
    $this->actingAs($users[$winner])->postJson(route($route.'sync', $code))
        ->assertOk()->assertJsonPath('wager.payout', 600);
    $this->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page->where('entries.0.game', 'lieng')
        ->where('entries.0.matchId', $game['id'])->where('entries.0.winner.userId', $users[$winner]->id));
    $this->travel(Hand::BETWEEN_SECONDS)->seconds();
    foreach ($users->take(6) as $user) {
        $this->actingAs($user)->postJson(route($route.'sync', $code))->assertOk();
    }
    $this->postJson(route($route.'sync', $code))->assertOk()
        ->assertJsonPath('room.status', 'playing')->assertJsonPath('game.stake', 100)
        ->assertJsonPath('game.pot', 600)->assertJsonMissing(['id' => $game['id']]);
});

test('a custom raise is capped by the held stack and all-in contributes exactly the remaining chips', function () {
    $hand = Hand::deal([
        ['id' => 1, 'name' => 'A', 'bot' => false],
        ['id' => 2, 'name' => 'B', 'bot' => false],
        ['id' => 3, 'name' => 'C', 'bot' => false],
    ], 'online', 100, 0);
    $balances = [1 => 200, 2 => 200, 3 => 200];
    expect(fn () => $hand->play(0, 'raise', 201, $balances))->toThrow(ValidationException::class);
    $hand->play(0, 'raise', 41, $balances);
    $balances[1] -= 41;
    expect($hand->view(1, $balances)['actions']->call)->toBe(41);
    $hand->play(1, 'all-in', 200, $balances);
    expect($hand->view(2, $balances)['actions']->call)->toBe(200)
        ->and($hand->view(2, $balances)['actions']->{'all-in'})->toBe(200);
    $hand->play(2, 'call', 200, $balances);
    $hand->leave(1);
    expect($hand->store()['seats'][1]['folded'])->toBeFalse();
    $hand->play(0, 'fold');
    expect($hand->pot())->toBe(741)
        ->and($hand->view(2)['seats'][0]['cards'])->toBeNull()
        ->and($hand->view(2)['seats'][1]['allIn'])->toBeTrue()
        ->and($hand->store()['showdown'])->toBeTrue();
});

test('online all-in debits the whole balance and settles each layer by its actual contributors', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    $users = User::factory()->count(3)->create();
    $users[0]->forceFill(['vietcoin_balance' => 500])->save();
    $users[1]->forceFill(['vietcoin_balance' => 1750])->save();
    $users[2]->forceFill(['vietcoin_balance' => 7000])->save();
    $code = $this->actingAs($users[0])->postJson(route($route.'create'), ['name' => 'Bàn pot phụ', 'public' => true, 'stake' => 100])
        ->assertCreated()->json('code');
    foreach ($users->slice(1) as $user) {
        $this->actingAs($user)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    }
    foreach ($users as $user) {
        $this->actingAs($user)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    }
    $this->actingAs($users[0])->postJson(route($route.'deal', $code))->assertOk()->assertJsonPath('walletBalance', 400);
    $room = LiengRoom::query()->where('code', $code)->firstOrFail();
    $state = $room->hand;
    $state['seats'][0]['cards'] = [48, 49, 50];
    $state['seats'][1]['cards'] = [40, 41, 42];
    $state['seats'][2]['cards'] = [0, 5, 10];
    $state['turn'] = 2;
    $room->update(['hand' => $state]);
    $this->actingAs($users[2])->postJson(route($route.'sync', $code))->assertOk()->assertJsonPath('game.actions.all-in', 6900);
    app(Vietcoin::class)->transfer(User::factory()->create(), (string) Str::uuid(), VietcoinAccount::numberFor($users[2]->id), 2000, null);
    $revision = ['id' => $state['id'], 'version' => 0];
    $this->postJson(route($route.'move', $code), $revision + ['action' => 'all-in'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->postJson(route($route.'move', $code), $revision + ['action' => 'all-in', 'amount' => 6900])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->postJson(route($route.'move', $code), $revision + ['action' => 'raise', 'amount' => 8901])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');
    $game = $this->postJson(route($route.'move', $code), $revision + ['action' => 'all-in', 'amount' => 8900])
        ->assertOk()->assertJsonPath('walletBalance', 0)->assertJsonPath('game.seats.2.paid', 9000)->json('game');
    $this->postJson(route($route.'move', $code), $revision + ['action' => 'all-in', 'amount' => 8900])
        ->assertConflict()->assertJsonPath('walletBalance', 0)->assertJsonPath('game.version', 1);

    foreach ([400, 1650] as $index => $amount) {
        $this->actingAs($users[$index])->postJson(route($route.'sync', $code))
            ->assertOk()->assertJsonPath('game.actions.call', $amount)->assertJsonPath('game.actions.all-in', $amount)
            ->assertJsonMissingPath('game.actions.raise');
        $game = $this->postJson(route($route.'move', $code), [
            'id' => $game['id'], 'version' => $game['version'], 'action' => $index === 0 ? 'all-in' : 'call', 'amount' => $amount,
        ])->assertOk()->json('game');
    }
    expect(array_column($game['seats'], 'awarded'))->toBe([1500, 2500, 0])
        ->and(array_column($game['seats'], 'returned'))->toBe([0, 0, 7250])
        ->and($users->map(fn (User $user): int => $user->refresh()->vietcoin_balance)->all())->toBe([1500, 2500, 7250]);
    $opponent = $users[2]->name;
    $account = VietcoinAccount::numberFor($users[2]->id);
    $users[2]->forceFill(['name' => 'Tên mới sau khi quyết toán'])->save();
    $this->actingAs($users[0])->get(route('vietcoin.index', ['direction' => 'in']))
        ->assertInertia(fn (Assert $page) => $page->has('entries', 3)
            ->where('entries.0.from.userId', $users[2]->id)->where('entries.0.from.name', $opponent)
            ->where('entries.0.from.accountNumber', $account)->where('entries.0.delta', 500)
            ->where('entries.1.from.userId', $users[1]->id)->where('entries.1.delta', 500)
            ->where('entries.2.kind', 'stake_return')->where('entries.2.delta', 500));
    $this->actingAs($users[1])->get(route('vietcoin.index', ['direction' => 'in']))
        ->assertInertia(fn (Assert $page) => $page->has('entries', 2)
            ->where('entries.0.kind', 'win')->where('entries.0.from.userId', $users[2]->id)->where('entries.0.delta', 1250)
            ->where('entries.1.kind', 'stake_return')->where('entries.1.delta', 1250));
    $this->actingAs($users[2])->get(route('vietcoin.index', ['direction' => 'in']))
        ->assertInertia(fn (Assert $page) => $page->has('entries', 2)->where('entries.1.kind', 'transfer')->where('entries.1.delta', 2000)
            ->where('entries.0.kind', 'refund')->where('entries.0.delta', 7250));
});

test('online stake votes use the human majority and apply late silent votes only to future hands', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    [$host, $first, $second] = User::factory()->count(3)->create();
    $code = $this->actingAs($host)->postJson(route($route.'create'), ['name' => 'Bàn biểu quyết', 'public' => true, 'stake' => 100])
        ->assertCreated()->json('code');
    foreach ([$first, $second] as $user) {
        $this->actingAs($user)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    }
    $this->postJson(route($route.'request-stake', $code), ['stake' => 137])->assertOk()->assertJsonPath('room.requestedStake', 137);
    $this->postJson(route($route.'propose', $code), ['stake' => 137])->assertForbidden();
    $this->postJson(route($route.'bots', $code), ['count' => 1])->assertForbidden();
    $this->actingAs($host)->postJson(route($route.'sync', $code))->assertOk()->assertJsonPath('room.requests.0.stake', 137);
    $this->postJson(route($route.'bots', $code), ['count' => 4])->assertUnprocessable();
    $botSeats = $this->postJson(route($route.'bots', $code), ['count' => 2])->assertOk()->assertJsonPath('room.occupied', 5)
        ->assertJsonCount(2, 'room.botSeats')->json('room.botSeats');

    $vote = $this->postJson(route($route.'propose', $code), ['stake' => 137])
        ->assertOk()->assertJsonPath('room.proposal.total', 3)->json('room.proposal.id');
    foreach ([$first, $second] as $user) {
        $this->actingAs($user)->postJson(route($route.'vote', $code), ['id' => $vote, 'agree' => false])->assertOk();
    }
    $this->postJson(route($route.'sync', $code))->assertOk()->assertJsonPath('room.stake', 100)->assertJsonPath('room.proposal', null);
    foreach ([$host, $first, $second] as $user) {
        $this->actingAs($user)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    }
    $game = $this->actingAs($host)->postJson(route($route.'deal', $code))
        ->assertOk()->assertJsonCount(5, 'game.seats')
        ->assertJsonPath('game.seats.3.botId', $botSeats[0]['botId'])->assertJsonPath('game.seats.4.name', $botSeats[1]['name'])
        ->assertJsonPath('game.seats.3.bot', true)->assertJsonPath('game.seats.3.cards', null)->json('game.id');
    $vote = $this->postJson(route($route.'propose', $code), ['stake' => 137])->assertOk()->json('room.proposal.id');
    $this->actingAs($first)->postJson(route($route.'vote', $code), ['id' => $vote, 'agree' => false])->assertOk();
    $this->travel(Rooms::VOTE_SECONDS)->seconds();
    $this->actingAs($host)->postJson(route($route.'sync', $code))->assertOk()
        ->assertJsonPath('room.stake', 137)->assertJsonPath('room.proposal', null)
        ->assertJsonPath('game.id', $game)->assertJsonPath('game.stake', 100)
        ->assertJsonPath('game.seats.3.cards', null);
    $this->actingAs($second)->postJson(route($route.'vote', $code), ['id' => $vote, 'agree' => false])->assertConflict();
});

test('only the host can add bots and a mixed table runs the bots server-side', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    $host = User::factory()->create();
    $code = $this->actingAs($host)->postJson(route($route.'create'), ['name' => 'Bàn cùng máy', 'public' => false, 'stake' => 100])
        ->assertCreated()->json('code');
    $this->postJson(route($route.'bots', $code), ['count' => 1])->assertOk();
    $this->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    $this->postJson(route($route.'deal', $code))->assertOk();
    $room = LiengRoom::query()->where('code', $code)->firstOrFail();
    $hand = $room->hand;
    $hand['turn'] = 1;
    $hand['botAt'] = now()->getTimestampMs() + 900;
    $room->hand = $hand;
    $room->save();
    $this->postJson(route($route.'sync', $code))->assertOk()
        ->assertJsonPath('game.turn', 1)->assertJsonPath('game.seats.1.cards', null);
    $this->travel(1)->seconds();
    $this->postJson(route($route.'sync', $code))->assertOk()
        ->assertJsonPath('game.version', 1)->assertJsonPath('game.turn', 0)
        ->assertJsonPath('game.seats.1.cards', null);
    $this->postJson(route($route.'leave', $code))->assertNoContent();
    $this->assertDatabaseMissing('lieng_rooms', ['code' => $code]);
    expect($host->refresh()->vietcoin_balance)->toBe(9900);
});

test('online auto-deal pauses before taking any chips when a player cannot fund the next hand', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    $users = User::factory()->count(2)->create();
    $code = $this->actingAs($users[0])->postJson(route($route.'create'), ['name' => 'Bàn tất tay', 'public' => true, 'stake' => 3000])
        ->assertCreated()->json('code');
    $this->actingAs($users[1])->postJson(route($route.'join'), ['code' => $code, 'stake' => 3000])->assertOk();
    foreach ($users as $user) {
        $this->actingAs($user)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 3000])->assertOk();
    }
    $game = $this->actingAs($users[0])->postJson(route($route.'deal', $code))->assertOk()->json('game');
    $room = LiengRoom::query()->where('code', $code)->firstOrFail();
    $state = $room->hand;
    $state['seats'][0]['cards'] = [48, 49, 50];
    $state['seats'][1]['cards'] = [0, 5, 10];
    $room->update(['hand' => $state]);
    foreach (['all-in', 'call'] as $action) {
        $game = $this->actingAs($users[$game['turn']])->postJson(route($route.'move', $code), [
            'id' => $game['id'], 'version' => $game['version'], 'action' => $action, 'amount' => 7000,
        ])->assertOk()->json('game');
    }
    $winner = $users[$game['winner']];
    $loser = $users[1 - $game['winner']];
    expect($winner->refresh()->vietcoin_balance)->toBe(20000)
        ->and($loser->refresh()->vietcoin_balance)->toBe(0);
    $this->travel(Hand::BETWEEN_SECONDS)->seconds();
    foreach ([$winner, $loser, $winner] as $user) {
        $reply = $this->actingAs($user)->postJson(route($route.'sync', $code))->assertOk();
    }
    $reply->assertJsonPath('room.paused', true)->assertJsonPath('game.id', $game['id'])
        ->assertJsonPath('walletBalance', 20000)->assertJsonPath('room.funding.affected.0.amount', 3000);
    $this->postJson(route($route.'loan', $code), ['userId' => $loser->id, 'amount' => 3000])->assertOk();
    $offer = $this->actingAs($loser)->postJson(route($route.'sync', $code))
        ->assertOk()->assertJsonPath('room.funding.missing', 3000)
        ->assertJsonPath('room.funding.affected', [])->json('room.funding.offer.id');
    $this->postJson(route($route.'loan-reply', $code), ['id' => $offer, 'accept' => true])
        ->assertOk()->assertJsonPath('room.funding.missing', 0)->assertJsonPath('walletBalance', 3000);
    // An exact loan used to trigger an immediate all-in showdown on the next sync.
    $this->travel(Hand::BETWEEN_SECONDS + 1)->seconds();
    $this->actingAs($winner)->postJson(route($route.'sync', $code))
        ->assertOk()->assertJsonPath('room.funding.awaitingResume', true)
        ->assertJsonPath('room.nextAt', null)->assertJsonPath('game.id', $game['id']);
    $this->postJson(route($route.'deal', $code))->assertUnprocessable();
    $this->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 3000, 'resumeLoan' => $offer])->assertConflict();
    expect($loser->refresh()->vietcoin_balance)->toBe(3000);
    $this->actingAs($loser)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 3000, 'resumeLoan' => $offer])
        ->assertOk()->assertJsonPath('room.funding.awaitingResume', false)->assertJsonPath('game.id', $game['id']);
    $this->travel(Hand::BETWEEN_SECONDS + 1)->seconds();
    foreach ([$winner, $loser, $winner] as $player) {
        $reply = $this->actingAs($player)->postJson(route($route.'sync', $code))->assertOk();
    }
    $reply->assertJsonPath('room.status', 'finished')->assertJsonPath('game.stake', 3000)
        ->assertJsonMissing(['id' => $game['id']]);
});

test('only the host can remove a player short of funds and removal cancels their pending loan', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    [$host, $guest, $other] = User::factory()->count(3)->create();
    $code = $this->actingAs($host)->postJson(route($route.'create'), ['name' => 'Bàn kiểm tra chủ phòng', 'public' => true, 'stake' => 100])
        ->assertCreated()->json('code');
    foreach ([$guest, $other] as $user) {
        $this->actingAs($user)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    }
    $this->actingAs($host)->postJson(route($route.'kick', $code), ['userId' => $guest->id])->assertConflict();
    $guest->forceFill(['vietcoin_balance' => 0])->save();
    $this->actingAs($other)->postJson(route($route.'sync', $code))->assertOk()
        ->assertJsonPath('room.funding.missing', 0)->assertJsonPath('room.funding.affected', [])
        ->assertJsonPath('room.funding.offer', null);
    $this->postJson(route($route.'kick', $code), ['userId' => $guest->id])->assertForbidden();
    $this->postJson(route($route.'loan', $code), ['userId' => $guest->id, 'amount' => 300])->assertForbidden();
    $this->actingAs($host)->postJson(route($route.'loan', $code), ['userId' => $guest->id, 'amount' => 100])
        ->assertOk()->assertJsonPath('room.funding.affected.0.waitingForReply', true);
    $offer = $this->actingAs($guest)->postJson(route($route.'sync', $code))
        ->assertOk()->assertJsonPath('room.funding.missing', 100)
        ->assertJsonPath('room.funding.offer.amount', 100)->json('room.funding.offer.id');
    $this->actingAs($other)->postJson(route($route.'loan-reply', $code), ['id' => $offer, 'accept' => true])->assertNotFound();
    $this->actingAs($host)->postJson(route($route.'kick', $code), ['userId' => $guest->id])
        ->assertOk()->assertJsonPath('room.occupied', 2)->assertJsonPath('room.funding.affected', []);
    $this->actingAs($guest)->postJson(route($route.'sync', $code))->assertForbidden()->assertJsonPath('kicked', true);
    $this->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertForbidden()->assertJsonPath('kicked', true);
    $this->assertDatabaseHas('lieng_loans', ['id' => $offer, 'status' => 'cancelled']);
    $this->assertDatabaseCount('vietcoin_transfers', 0);
});

test('Liêng loans require consent, survive leaving the room and can be repaid once through the wallet', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    [$host, $guest] = User::factory()->count(2)->create();
    $code = $this->actingAs($host)->postJson(route($route.'create'), ['name' => 'Bàn kiểm tra khoản vay', 'public' => false, 'stake' => 100])
        ->assertCreated()->json('code');
    $this->actingAs($guest)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    $guest->forceFill(['vietcoin_balance' => 20])->save();

    $this->actingAs($host)->postJson(route($route.'loan', $code), ['userId' => $guest->id, 'amount' => 80])
        ->assertOk()->assertJsonPath('walletBalance', 10000);
    $stale = $this->actingAs($guest)->postJson(route($route.'sync', $code))->assertOk()->json('room.funding.offer.id');
    $guest->forceFill(['vietcoin_balance' => 25])->save();
    $this->postJson(route($route.'loan-reply', $code), ['id' => $stale, 'accept' => true])
        ->assertConflict()->assertJsonPath('walletBalance', 25);
    $this->assertDatabaseCount('vietcoin_transfers', 0);

    $this->actingAs($host)->postJson(route($route.'loan', $code), ['userId' => $guest->id, 'amount' => 75])
        ->assertOk()->assertJsonPath('room.funding.affected.0.waitingForReply', true);
    $loan = $this->actingAs($guest)->postJson(route($route.'sync', $code))->assertOk()->json('room.funding.offer.id');
    $accept = ['id' => $loan, 'accept' => true];
    $host->forceFill(['vietcoin_balance' => 174])->save();
    $this->postJson(route($route.'loan-reply', $code), $accept)->assertUnprocessable()->assertJsonValidationErrors('loan');
    expect($guest->refresh()->vietcoin_balance)->toBe(25);
    $this->assertDatabaseCount('vietcoin_transfers', 0);
    $host->forceFill(['vietcoin_balance' => 10000])->save();
    $this->postJson(route($route.'loan-reply', $code), $accept)->assertOk()->assertJsonPath('walletBalance', 100);
    $this->postJson(route($route.'loan-reply', $code), $accept)->assertOk()->assertJsonPath('walletBalance', 100);
    expect($host->refresh()->vietcoin_balance)->toBe(9925);
    $this->assertDatabaseCount('vietcoin_transfers', 1);
    $this->postJson(route($route.'leave', $code))->assertNoContent();
    $this->actingAs($host)->postJson(route($route.'leave', $code))->assertNoContent();
    $this->assertDatabaseMissing('lieng_rooms', ['code' => $code]);
    $this->postJson(route('vietcoin.lieng-loans.repay', $loan))->assertNotFound();
    $this->actingAs($guest)->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page
        ->where('liengLoans.0.id', $loan)->where('liengLoans.0.amount', 75)
        ->where('liengLoans.0.payable', true)->where('entries.0.from.userId', $host->id));
    $this->deleteJson(route('profile.destroy'), ['password' => 'password'])->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->assertAuthenticatedAs($guest);
    $this->post(route('vietcoin.lieng-loans.repay', $loan))->assertRedirect(route('vietcoin.index'));
    $this->post(route('vietcoin.lieng-loans.repay', $loan))->assertRedirect(route('vietcoin.index'));
    $this->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page
        ->where('liengLoans', [])->where('entries.0.to.userId', $host->id)->where('entries.0.delta', -75));
    expect($host->refresh()->vietcoin_balance)->toBe(10000)->and($guest->refresh()->vietcoin_balance)->toBe(25);
    $this->assertDatabaseCount('vietcoin_transfers', 2);
    $this->assertDatabaseHas('lieng_loans', ['id' => $loan, 'status' => 'repaid', 'room_id' => null]);
    $this->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect(route('home'));
    expect($guest->fresh())->toBeNull();
});

test('a player can choose a non-host lender and pool winnings automatically clear the shared wallet debt', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    [$host, $borrower, $lender] = User::factory()->count(3)->create();
    $code = $this->actingAs($host)->postJson(route($route.'create'), ['name' => 'Bàn vay tự động', 'public' => false, 'stake' => 100])
        ->assertCreated()->json('code');
    foreach ([$borrower, $lender] as $user) {
        $this->actingAs($user)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    }
    $borrower->forceFill(['vietcoin_balance' => 0])->save();
    $this->actingAs($borrower)->postJson(route($route.'sync', $code))
        ->assertOk()->assertJsonPath('room.funding.lenders.1.id', $lender->id);
    $this->postJson(route($route.'loan-request', $code), ['userId' => $lender->id, 'amount' => 100])
        ->assertOk()->assertJsonPath('room.funding.requestedFrom', $lender->name);
    $id = $this->actingAs($lender)->postJson(route($route.'sync', $code))
        ->assertOk()->assertJsonPath('room.funding.requests.0.amount', 100)->json('room.funding.requests.0.id');
    $this->actingAs($borrower)->postJson(route($route.'loan-reply', $code), ['id' => $id, 'accept' => true])->assertForbidden();
    $this->actingAs($lender)->postJson(route($route.'loan-reply', $code), ['id' => $id, 'accept' => true])
        ->assertOk()->assertJsonPath('walletBalance', 9900);
    app(Loans::class)->collectPending();
    expect($borrower->refresh()->vietcoin_balance)->toBe(100);
    $this->assertDatabaseHas('lieng_loans', ['id' => $id, 'status' => 'active']);

    $this->actingAs($borrower)->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page->where('debtBalance', 100));
    $details = ['account' => VietcoinAccount::numberFor($host->id), 'amount' => 1];
    $this->postJson(route('vietcoin.transfer.preview'), $details)->assertUnprocessable()->assertJsonValidationErrors('account');
    $this->postJson(route('vietcoin.transfer.send'), $details + ['requestId' => (string) Str::uuid()])
        ->assertUnprocessable()->assertJsonValidationErrors('account');

    $pool = $this->postJson(route('games.pool.start'), ['mode' => 'computer', 'color' => 'w', 'stake' => 80])
        ->assertOk()->assertJsonPath('walletBalance', 20)->json('game.id');
    app(Vietcoin::class)->transfer($host, (string) Str::uuid(), VietcoinAccount::numberFor($borrower->id), 30, null);
    app(Loans::class)->collectPending();
    $this->assertDatabaseHas('lieng_loans', ['id' => $id, 'status' => 'active']);
    $win = (new PoolMatch($pool, 'computer', 'w'))->store();
    $win['breaking'] = false;
    $win['groups'] = ['w' => 'solid', 'b' => 'stripe'];
    $win['balls'] = [[0, 500.0, 240.0], [8, 500.0, 85.0], [10, 710.0, 320.0]];
    $this->withSession(['pool.match' => $win])->postJson(route('games.pool.shot'), [
        'id' => $pool, 'version' => 0, 'angle' => -90, 'power' => 52,
    ])->assertOk()->assertJsonPath('game.winner', 'w');
    app(Loans::class)->collectPending();
    $this->assertDatabaseHas('lieng_loans', ['id' => $id, 'status' => 'repaid']);
    expect($lender->refresh()->vietcoin_balance)->toBe(10000)->and($borrower->refresh()->vietcoin_balance)->toBe(110);
    $this->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page->where('debtBalance', 0));
    $this->postJson(route('vietcoin.transfer.preview'), $details)->assertOk();
});

test('empty Liêng rooms are removed and stale online rounds release funds', function () {
    $route = 'games.lieng.rooms.';
    [$first, $second] = User::factory()->count(2)->create();
    $code = $this->actingAs($first)->postJson(route($route.'create'), ['name' => 'Phòng hết giờ', 'public' => true])->assertCreated()->json('code');
    LiengRoom::query()->where('code', $code)->update(['waiting_until' => now()->subSecond()]);
    $this->postJson(route($route.'sync', $code))->assertOk()->assertJsonPath('room.status', 'closed');
    $this->postJson(route($route.'leave', $code))->assertNoContent();
    $this->assertDatabaseMissing('lieng_rooms', ['code' => $code]);

    $code = $this->postJson(route($route.'create'), ['name' => 'Phòng mất kết nối', 'public' => true, 'stake' => 91])->assertCreated()->json('code');
    $this->actingAs($second)->postJson(route($route.'join'), ['code' => $code, 'stake' => 91])->assertOk();
    $this->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 91])->assertOk();
    $this->actingAs($first)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 91])->assertOk();
    $game = $this->postJson(route($route.'deal', $code))->assertOk()->assertJsonPath('walletBalance', 9909)->json('game');
    $this->travel(91)->seconds();
    app(Rooms::class)->prune();
    $this->assertDatabaseMissing('lieng_rooms', ['code' => $code]);
    $this->assertDatabaseHas('lieng_wagers', ['match_id' => $game['id'], 'status' => 'refunded']);
    expect($first->refresh()->vietcoin_balance)->toBe(10000)->and($second->refresh()->vietcoin_balance)->toBe(10000);
});

test('an expired offer cannot be accepted after both players renew their presence', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    [$host, $guest] = User::factory()->count(2)->create();
    $code = $this->actingAs($host)->postJson(route($route.'create'), ['name' => 'Đề nghị hết hạn', 'public' => false, 'stake' => 100])
        ->assertCreated()->json('code');
    $this->actingAs($guest)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    $guest->forceFill(['vietcoin_balance' => 0])->save();
    $this->actingAs($host)->postJson(route($route.'loan', $code), ['userId' => $guest->id, 'amount' => 100])->assertOk();
    $this->travel(LiengRoom::PRESENCE_SECONDS - 1)->seconds();
    $this->postJson(route($route.'sync', $code))->assertOk();
    $offer = $this->actingAs($guest)->postJson(route($route.'sync', $code))->assertOk()->json('room.funding.offer.id');
    $this->travel(1)->second();
    $this->postJson(route($route.'loan-reply', $code), ['id' => $offer, 'accept' => true])->assertConflict();
    $this->assertDatabaseHas('lieng_loans', ['id' => $offer, 'status' => 'cancelled']);
    $this->assertDatabaseCount('vietcoin_transfers', 0);
    expect($host->refresh()->vietcoin_balance)->toBe(10000)->and($guest->refresh()->vietcoin_balance)->toBe(0);
});

test('a competing loan is cancelled and an all-in can only use funds left after pending collection', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    [$host, $borrower, $peer] = User::factory()->count(3)->create();
    $code = $this->actingAs($host)->postJson(route($route.'create'), ['name' => 'Chờ thu nợ', 'public' => false, 'stake' => 100])
        ->assertCreated()->json('code');
    foreach ([$borrower, $peer] as $user) {
        $this->actingAs($user)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    }
    $borrower->forceFill(['vietcoin_balance' => 0])->save();
    $this->actingAs($host)->postJson(route($route.'loan', $code), ['userId' => $borrower->id, 'amount' => 100])->assertOk();
    $hostOffer = $this->actingAs($borrower)->postJson(route($route.'loan-request', $code), ['userId' => $peer->id, 'amount' => 100])
        ->assertOk()->json('room.funding.offer.id');
    $peerRequest = $this->actingAs($peer)->postJson(route($route.'sync', $code))->assertOk()->json('room.funding.requests.0.id');
    $this->postJson(route($route.'loan-reply', $code), ['id' => $peerRequest, 'accept' => true])->assertOk();
    $this->actingAs($borrower)->postJson(route($route.'loan-reply', $code), ['id' => $hostOffer, 'accept' => true])->assertConflict();
    $this->assertDatabaseCount('vietcoin_transfers', 1);
    $this->assertDatabaseHas('lieng_loans', ['id' => $hostOffer, 'status' => 'cancelled']);

    $id = $this->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => 10])
        ->assertOk()->assertJsonPath('game.actions.all-in', 90)->json('game.id');
    $this->postJson(route('vietcoin.lieng-loans.repay', $peerRequest))->assertUnprocessable();
    $wallet = app(Vietcoin::class);
    DB::transaction(function () use ($wallet, $host, $borrower, $id) {
        // Hold the after-commit worker back to exercise the window before collection.
        $wallet->transfer($host, (string) Str::uuid(), VietcoinAccount::numberFor($borrower->id), 50, null);
        expect($borrower->refresh()->vietcoin_balance)->toBe(140)->and($wallet->balance($borrower))->toBe(40);
        $move = ['id' => $id, 'version' => 0, 'action' => 'all-in'];
        foreach ([90, 140] as $amount) {
            $this->postJson(route('games.lieng.act'), $move + ['amount' => $amount])
                ->assertUnprocessable()->assertJsonValidationErrors('amount')->assertJsonPath('game.actions.all-in', 40);
        }
        $this->postJson(route('games.lieng.act'), $move + ['amount' => 40])
            ->assertOk()->assertJsonPath('walletBalance', 0)->assertJsonPath('game.seats.0.paid', 50);
        expect($borrower->refresh()->vietcoin_balance)->toBe(100);
    });
    app(Loans::class)->collectPending();
    $this->post(route('vietcoin.lieng-loans.repay', $peerRequest))->assertRedirect(route('vietcoin.index'));
    app(Loans::class)->collectPending();
    $this->assertDatabaseHas('lieng_loans', ['id' => $peerRequest, 'status' => 'repaid']);
    $this->assertDatabaseCount('vietcoin_transfers', 3);
    expect($peer->refresh()->vietcoin_balance)->toBe(10000)
        ->and($host->refresh()->vietcoin_balance)->toBe(9950)
        ->and($borrower->refresh()->vietcoin_balance)->toBe(0);
});

test('a server deadline ends a timed-out action without exposing folded cards', function () {
    $hand = Hand::deal([
        ['id' => 1, 'name' => 'A', 'bot' => false],
        ['id' => 2, 'name' => 'B', 'bot' => false],
    ], 'online', 0, 0);
    $hand->play(0, 'raise');
    $this->travel(Hand::TURN_SECONDS + 1)->seconds();
    expect($hand->expireTurn())->toBeTrue()
        ->and($hand->store()['winner'])->toBe(0)
        ->and($hand->view(0)['seats'][1]['cards'])->toBeNull()
        ->and($hand->view(0)['lastMove'])->toBe(['seat' => 1, 'action' => 'fold'])
        ->and($hand->view(0)['deadline'])->toBeNull();
});

test('two debts reserve the oldest affordable payment and retry a full lender wallet without paying twice', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    [$first, $second, $borrower, $sender] = User::factory()->count(4)->create();
    $code = $this->actingAs($first)->postJson(route($route.'create'), ['name' => 'Hai khoản vay', 'public' => false, 'stake' => 100])
        ->assertCreated()->json('code');
    foreach ([$second, $borrower] as $user) {
        $this->actingAs($user)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    }
    $borrower->forceFill(['vietcoin_balance' => 0])->save();
    $loans = [];
    foreach ([$first, $second] as $lender) {
        $this->actingAs($borrower)->postJson(route($route.'loan-request', $code), ['userId' => $lender->id, 'amount' => 100])->assertOk();
        $loan = $this->actingAs($lender)->postJson(route($route.'sync', $code))->assertOk()->json('room.funding.requests.0.id');
        $this->postJson(route($route.'loan-reply', $code), ['id' => $loan, 'accept' => true])->assertOk();
        $loans[] = $loan;
        $this->actingAs($borrower)->postJson(route('games.pool.start'), ['mode' => 'computer', 'color' => 'w', 'stake' => 100])
            ->assertOk()->assertJsonPath('walletBalance', 0);
    }
    $wallet = app(Vietcoin::class);
    $account = VietcoinAccount::numberFor($borrower->id);
    $first->forceFill(['vietcoin_balance' => Vietcoin::MAX_BALANCE])->save();
    $wallet->transfer($sender, (string) Str::uuid(), $account, 125, null);
    app(Loans::class)->collectPending();
    expect($wallet->balance($borrower))->toBe(25)->and($borrower->refresh()->vietcoin_balance)->toBe(125);
    $this->postJson(route('vietcoin.lieng-loans.repay', $loans[1]))->assertUnprocessable();
    $this->assertDatabaseCount('vietcoin_transfers', 3);

    $first->forceFill(['vietcoin_balance' => 9900])->save();
    app(Loans::class)->collectPending();
    $this->assertDatabaseHas('lieng_loans', ['id' => $loans[0], 'status' => 'repaid']);
    $this->assertDatabaseHas('lieng_loans', ['id' => $loans[1], 'status' => 'active']);
    $this->postJson(route('vietcoin.transfer.preview'), ['account' => VietcoinAccount::numberFor($sender->id), 'amount' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('account');
    $wallet->transfer($sender, (string) Str::uuid(), $account, 75, null);
    app(Loans::class)->collectPending();
    $this->assertDatabaseCount('vietcoin_transfers', 6);
    expect(Loans::hasDebt($borrower->id))->toBeFalse()
        ->and($first->refresh()->vietcoin_balance)->toBe(10000)
        ->and($second->refresh()->vietcoin_balance)->toBe(10000)
        ->and($borrower->refresh()->vietcoin_balance)->toBe(0);
});

test('a paid solo move survives stale session writes and expiry settles an all-in exactly once', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    $id = $this->actingAs($user)->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => 100])
        ->assertOk()->assertJsonPath('walletBalance', 9900)->json('game.id');
    $stale = session('lieng.hand');
    $wager = LiengWager::query()->where('match_id', $id)->where('user_id', $user->id)->sole();
    $state = $wager->solo_hand;
    $state['seats'][0]['cards'] = [48, 49, 50];
    for ($seat = 1; $seat <= 5; $seat++) {
        $state['seats'][$seat]['cards'] = [4 * $seat, 4 * $seat + 1, 4 * $seat + 2];
    }
    $wager->update(['solo_hand' => $state]);
    $move = ['id' => $id, 'version' => 0, 'action' => 'all-in'];
    $this->postJson(route('games.lieng.act'), $move)->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->postJson(route('games.lieng.act'), $move + ['amount' => 9899])->assertUnprocessable();
    $this->postJson(route('games.lieng.act'), $move + ['amount' => 9900])->assertOk()
        ->assertJsonPath('walletBalance', 0)->assertJsonPath('game.seats.0.paid', 10000);
    $this->withSession(['lieng.hand' => $stale])->postJson(route('games.lieng.act'), $move + ['amount' => 9900])
        ->assertConflict()->assertJsonPath('game.version', 1)->assertJsonPath('game.seats.0.allIn', true);
    $this->postJson(route('games.lieng.act'), ['id' => $id, 'version' => 0, 'action' => 'fold'])->assertConflict();
    expect($wager->refresh()->reserved)->toBe(10000)
        ->and($wager->solo_hand['version'])->toBe(1)
        ->and(VietcoinEntry::query()->where('user_id', $user->id)->count())->toBe(2);

    $this->travel(1)->day();
    $wallet = app(Vietcoin::class);
    $wallet->reconcileLieng();
    $wager->refresh();
    $balance = $user->refresh()->vietcoin_balance;
    expect($wager->status)->toBe('paid')->and($wager->solo_hand)->toBeNull()
        ->and($balance)->toBeGreaterThanOrEqual(10500)->toBeLessThanOrEqual(10000 + array_sum(array_column($state['seats'], 'stack')))
        ->and($balance)->toBe($wager->reserved - $wager->committed + $wager->payout);
    $wallet->reconcileLieng();
    $this->postJson(route('games.lieng.act'), $move + ['amount' => 9900])->assertConflict();
    expect($user->refresh()->vietcoin_balance)->toBe($balance)
        ->and((int) VietcoinEntry::query()->where('user_id', $user->id)->sum('delta'))->toBe($balance - 10000);
});

test('pruning a disconnected table honors the all-in and returns only its unmatched excess', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    $users = User::factory()->count(2)->create();
    $code = $this->actingAs($users[0])->postJson(route($route.'create'), ['name' => 'Mất mạng', 'public' => false, 'stake' => 100])
        ->assertCreated()->json('code');
    $this->actingAs($users[1])->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    foreach ($users as $user) {
        $this->actingAs($user)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    }
    $game = $this->actingAs($users[0])->postJson(route($route.'deal', $code))->assertOk()->json('game');
    $bettor = $users[$game['turn']];
    $other = $users[1 - $game['turn']];
    $this->actingAs($bettor)->postJson(route($route.'move', $code), [
        'id' => $game['id'], 'version' => 0, 'action' => 'all-in', 'amount' => 9900,
    ])->assertOk()->assertJsonPath('walletBalance', 0);
    $this->travel(LiengRoom::PRESENCE_SECONDS + 1)->seconds();
    app(Rooms::class)->prune();
    app(Vietcoin::class)->reconcileLieng();
    $this->assertDatabaseMissing('lieng_rooms', ['code' => $code]);
    $this->assertDatabaseHas('lieng_wagers', ['user_id' => $bettor->id, 'status' => 'paid', 'committed' => 100, 'payout' => 200]);
    $this->assertDatabaseHas('vietcoin_entries', ['user_id' => $bettor->id, 'kind' => 'refund', 'delta' => 9900]);
    expect($bettor->refresh()->vietcoin_balance)->toBe(10100)->and($other->refresh()->vietcoin_balance)->toBe(9900);
});

test('a matched side pot survives both contributors leaving before the short stack responds', function () {
    $players = array_map(fn (int $id): array => ['id' => $id, 'name' => "Ghế {$id}", 'bot' => false], range(1, 4));
    $hand = Hand::deal($players, 'online', 100, 0);
    $balances = [1 => 900, 2 => 900, 3 => 100, 4 => 0];
    $hand->startWalletTurns([4]);
    $hand->play(0, 'raise', 400, $balances);
    $hand->play(1, 'call', 400, $balances);
    $hand->leave(0);
    $hand->leave(1);
    $hand->play(2, 'fold');
    $result = $hand->settlement();
    expect($result['refunds'])->toBe([])
        ->and($result['awards'])->toBe([3 => 1200])
        ->and($result['sources'][3])->toBe([500, 500, 100, 100]);
});

test('winning only a side pot reports the net change after all stakes and refunds', function (int $middle, string $outcome, int $net) {
    $players = array_map(fn (int $id): array => ['id' => $id, 'name' => "Ghế {$id}", 'bot' => false], range(1, 3));
    $state = Hand::deal($players, 'online', 100, 0)->store();
    $state['seats'][0]['cards'] = [48, 49, 50];
    $state['seats'][1]['cards'] = [40, 41, 42];
    $state['seats'][2]['cards'] = [0, 5, 10];
    $hand = new Hand($state);
    $balances = [1 => 900, 2 => $middle - 100, 3 => 3900];
    foreach ($balances as $id => $amount) {
        $hand->play($id - 1, $id === 3 ? 'call' : 'all-in', $id === 3 ? $middle - 100 : $amount, $balances);
    }
    $view = $hand->view(1);
    expect($view['winner'])->toBe(0)
        ->and($view['seats'][1]['awarded'])->toBe(2 * ($middle - 1000))
        ->and($view['result'])->toBe(['net' => $net, 'outcome' => $outcome])
        ->and($hand->view(null)['result'])->toBeNull();
})->with([[1100, 'loss', -900], [2000, 'draw', 0], [3000, 'win', 1000]]);

test('leaving just as auto-deal is due does not charge another ante', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    $users = User::factory()->count(2)->create();
    $code = $this->actingAs($users[0])->postJson(route($route.'create'), ['name' => 'Rời bàn', 'public' => false, 'stake' => 100])
        ->assertCreated()->json('code');
    $this->actingAs($users[1])->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    foreach ($users as $user) {
        $this->actingAs($user)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    }
    $game = $this->actingAs($users[0])->postJson(route($route.'deal', $code))->assertOk()->json('game');
    $this->actingAs($users[$game['turn']])->postJson(route($route.'move', $code), [
        'id' => $game['id'], 'version' => 0, 'action' => 'fold',
    ])->assertOk()->assertJsonPath('walletBalance', 9900);
    $this->travel(Hand::BETWEEN_SECONDS - 1)->seconds();
    foreach ($users as $user) {
        $this->actingAs($user)->postJson(route($route.'sync', $code))->assertOk();
    }
    $this->travel(1)->second();
    $this->actingAs($users[$game['turn']])->postJson(route($route.'leave', $code), [
        'finishedHand' => $game['id'],
    ])->assertNoContent();
    $this->assertDatabaseCount('lieng_wagers', 2);
    expect($users[$game['turn']]->refresh()->vietcoin_balance)->toBe(9900);
});

test('leaving from an old result cannot fold the new online hand', function () {
    $this->freezeTime();
    $route = 'games.lieng.rooms.';
    $users = User::factory()->count(2)->create();
    $code = $this->actingAs($users[0])->postJson(route($route.'create'), [
        'name' => 'Ván mới', 'public' => false, 'stake' => 100,
    ])->assertCreated()->json('code');
    $this->actingAs($users[1])->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    foreach ($users as $user) {
        $this->actingAs($user)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    }
    $game = $this->actingAs($users[0])->postJson(route($route.'deal', $code))->assertOk()->json('game');
    $this->actingAs($users[$game['turn']])->postJson(route($route.'move', $code), [
        'id' => $game['id'], 'version' => 0, 'action' => 'fold',
    ])->assertOk();
    $this->travel(Hand::BETWEEN_SECONDS - 1)->seconds();
    foreach ($users as $user) {
        $this->actingAs($user)->postJson(route($route.'sync', $code))->assertOk();
    }
    $this->travel(1)->second();
    $new = $this->postJson(route($route.'sync', $code))->assertOk()->assertJsonPath('room.status', 'playing')->json('game.id');
    expect($new)->not->toBe($game['id']);
    $this->actingAs($users[0])->postJson(route($route.'leave', $code), ['finishedHand' => $game['id']])
        ->assertConflict()->assertJsonPath('game.id', $new)->assertJsonPath('game.version', 0)
        ->assertJsonCount(2, 'room.members')->assertJsonPath('game.seats.0.folded', false);
});

test('solo Liêng credits the full pot and unused hold, or offers the guest bonus once', function (int $stake, bool $exit) {
    $this->freezeTime();
    if ($stake > 0) {
        $this->actingAs(User::factory()->create());
    }
    $id = $this->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => $stake])
        ->assertOk()->json('game.id');
    $this->postJson(route('games.lieng.leave'), ['id' => $id, 'version' => 0])->assertConflict();
    $state = session('lieng.hand');
    $state['seats'][0]['cards'] = [48, 49, 50];
    for ($seat = 1; $seat < 6; $seat++) {
        $state['seats'][$seat]['cards'] = [($seat - 1) * 3, ($seat - 1) * 3 + 1, ($seat - 1) * 3 + 2];
        $state['seats'][$seat]['acted'] = true;
    }
    $this->withSession(['lieng.hand' => $state]);
    if ($stake > 0) {
        LiengWager::query()->where('match_id', $id)->where('bot_count', 0)->sole()->update(['solo_hand' => $state]);
    }
    $details = ['id' => $id, 'version' => 0, 'action' => 'check'];
    $result = $this->postJson(route('games.lieng.act'), $details)->assertOk()
        ->assertJsonPath('game.winner', 0)->assertJsonPath('game.showdown', true);
    if ($stake > 0) {
        $result->assertJsonPath('walletBalance', 10505)->assertJsonPath('wager.payout', 606);
    } else {
        $result->assertJsonPath('guestReward', 500)->assertJsonPath('walletBalance', null);
    }
    $this->postJson(route('games.lieng.act'), $details)->assertConflict();
    $next = ['id' => $id, 'version' => $result->json('game.version')];
    $this->postJson(route('games.lieng.next'), $next)->assertConflict();
    if ($exit) {
        $entries = VietcoinEntry::count();
        $this->postJson(route('games.lieng.leave'), $next)->assertNoContent()
            ->assertSessionMissing('lieng.hand')->assertSessionMissing('lieng.owner');
        $this->travel(Hand::BETWEEN_SECONDS)->seconds();
        $this->postJson(route('games.lieng.next'), $next)->assertConflict()->assertJsonPath('game', null);
        $this->postJson(route('games.lieng.leave'), $next)->assertNoContent();
        expect(VietcoinEntry::count())->toBe($entries + ($stake > 0 ? 5 : 0));
        if ($stake === 0) {
            expect(session('vietcoin.guestReward.id'))->toBe($id);
        }

        return;
    }
    $this->travel(Hand::BETWEEN_SECONDS)->seconds();
    $this->postJson(route('games.lieng.next'), $next + ['stake' => 100000])
        ->assertOk()->assertJsonPath('game.stake', $stake)->assertJsonMissing(['id' => $id]);
    $this->postJson(route('games.lieng.next'), $next)->assertConflict();
})->with([0, 101])->with([false, true]);

test('card loans use the exact chosen amount, discard stale requests and keep the hand private', function (string $game) {
    $this->freezeTime();
    $route = "games.$game.rooms.";
    [$lender, $player] = User::factory()->count(2)->create();
    $code = $this->actingAs($lender)->postJson(route($route.'create'), ['name' => 'Bàn vay', 'public' => true, 'stake' => 100])
        ->assertCreated()->json('code');
    $this->actingAs($player)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    foreach ([$player, $lender] as $user) {
        $this->actingAs($user)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    }
    $required = 100;
    $player->forceFill(['vietcoin_balance' => 0])->save();
    $request = ['userId' => $lender->id, 'shortfall' => $required, 'amount' => 3000];
    $endpoint = route($route.'loan-request', $code);
    $this->actingAs($player)->postJson($endpoint, ['amount' => 0] + $request)->assertUnprocessable();
    $this->postJson($endpoint, ['amount' => 10000] + $request)->assertUnprocessable();
    $this->postJson($endpoint, ['shortfall' => 1] + $request)->assertConflict();
    $this->postJson($endpoint, $request)->assertOk()->assertJsonPath('game', null)->assertJsonPath('room.funding.requestedAmount', 3000);
    $sync = route($route.'sync', $code);
    $reply = route($route.'loan-reply', $code);
    $id = $this->actingAs($lender)->postJson($sync)->assertJsonPath('room.funding.requests.0.amount', 3000)->json('room.funding.requests.0.id');
    $player->forceFill(['vietcoin_balance' => 10])->save();
    $this->postJson($reply, ['id' => $id, 'accept' => true])->assertConflict();
    $this->assertDatabaseCount('vietcoin_transfers', 0);
    $this->actingAs($player)->postJson($endpoint, ['shortfall' => $required - 10] + $request)->assertOk();
    $id = $this->actingAs($lender)->postJson($sync)->json('room.funding.requests.0.id');
    foreach ([1, 2] as $retry) {
        $this->postJson($reply, ['id' => $id, 'accept' => true])->assertOk()->assertJsonPath('walletBalance', 7000)
            ->assertJsonPath('room.members.1.ready', false)->assertJsonPath('game', null);
    }
    $this->assertDatabaseCount('vietcoin_transfers', 1);
    $this->assertDatabaseHas('lieng_loans', ['id' => $id, 'status' => 'active', 'amount' => 3000]);
    $this->postJson(route($route.'deal', $code))->assertUnprocessable();
    $this->actingAs($player)->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    $this->actingAs($lender)->postJson(route($route.'deal', $code))->assertOk();
    $state = LiengRoom::where('code', $code)->sole()->hand;
    $deposit = match ($game) {
        'phom' => 0,
        'poker' => $state['small'] === 1 ? 50 : 100,
        default => $required,
    };
    expect($player->refresh()->vietcoin_balance)->toBe(3010 - $deposit);
    $this->travel(25)->seconds();
    $this->actingAs($player)->postJson($endpoint, $request)->assertConflict();
    expect(LiengRoom::where('code', $code)->sole()->hand)->toEqual($state);
})->with(['lieng', 'phom', 'poker']);

test('new paid Liêng games default to private wallet stacks for humans and bots', function (bool $online) {
    $player = User::factory()->create(['vietcoin_balance' => 10000]);
    $this->actingAs($player);
    if ($online) {
        $route = 'games.lieng.rooms.';
        $code = $this->postJson(route($route.'create'), ['name' => 'Chơi theo ví', 'public' => false, 'stake' => 100])
            ->assertCreated()->json('code');
        $this->postJson(route($route.'bots', $code), ['count' => 1])->assertOk();
        $this->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
        $reply = $this->postJson(route($route.'deal', $code));
    } else {
        $reply = $this->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => 100]);
        $reply->assertJsonPath('game.actions.all-in', 9900);
    }
    $reply->assertOk()->assertJsonMissingPath('game.balanced')->assertJsonMissingPath('game.seats.1.stack')
        ->assertJsonPath('game.seats.1.cards', null);
    $funds = DB::table('bot_funds')->where('match_id', $reply->json('game.id'))->get();
    expect($funds)->toHaveCount($online ? 1 : 5);
    foreach ($funds as $fund) {
        expect($fund->held)->toBe(500)->and($fund->granted)->toBe(500);
    }
})->with([true, false]);

test('partial host offers leave the borrower waiting until fully funded and ready', function () {
    [$host, $player] = User::factory()->count(2)->create();
    $route = 'games.lieng.rooms.';
    $code = $this->actingAs($host)->postJson(route($route.'create'), ['name' => 'Bàn ghép', 'public' => true, 'stake' => 100])
        ->assertCreated()->json('code');
    $this->actingAs($player)->postJson(route($route.'join'), ['code' => $code, 'stake' => 100])->assertOk();
    $player->forceFill(['vietcoin_balance' => 0])->save();
    foreach ([[40, 100], [260, 60]] as [$amount, $shortfall]) {
        $this->actingAs($host)->postJson(route($route.'loan', $code), ['userId' => $player->id, 'amount' => $amount, 'shortfall' => $shortfall])->assertOk();
        $id = $this->actingAs($player)->postJson(route($route.'sync', $code))
            ->assertJsonPath('room.funding.offer.amount', $amount)->json('room.funding.offer.id');
        $this->postJson(route($route.'loan-reply', $code), ['id' => $id, 'accept' => true])->assertOk()
            ->assertJsonPath('room.funding.missing', max(0, $shortfall - $amount))
            ->assertJsonPath('room.members.1.ready', false)->assertJsonPath('game', null);
        if ($amount < $shortfall) {
            $this->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertUnprocessable();
        }
    }
    expect($host->refresh()->vietcoin_balance)->toBe(9700)
        ->and($player->refresh()->vietcoin_balance)->toBe(300);
    $this->assertDatabaseCount('vietcoin_transfers', 2);
});

test('a solo redeal counts a public shove only once across retries without revealing the read', function (int $stake) {
    $this->freezeTime();
    if ($stake) {
        $this->actingAs(User::factory()->create());
    }
    $game = $this->postJson(route('games.lieng.start'), ['mode' => 'computer', 'stake' => $stake])->assertOk()->json('game');
    $move = ['id' => $game['id'], 'version' => 0, 'action' => 'all-in', 'amount' => $game['actions']['all-in']];
    $this->postJson(route('games.lieng.act'), $move)->assertOk()
        ->assertJsonMissingPath('game.seats.0.shoved');
    $this->postJson(route('games.lieng.act'), $move)->assertConflict();
    $end = $this->postJson(route('games.lieng.act'), [
        'id' => $game['id'], 'version' => 1, 'action' => 'computer', 'batch' => true,
    ])->assertOk()->assertJsonMissingPath('frames.0.seats.0.shoveRate')->json('game');
    expect($end['winner'])->not->toBeNull();
    $this->travel(Hand::BETWEEN_SECONDS)->seconds();
    $next = ['id' => $game['id'], 'version' => $end['version']];
    $this->postJson(route('games.lieng.next'), $next)->assertOk()->assertJsonMissingPath('game.seats.0.shoveRate');
    $this->postJson(route('games.lieng.next'), $next)->assertConflict();
    expect(session('lieng.hand.seats.0.shoveRate'))->toBe(0.5);
})->with([0, 100]);

test('online Liêng keeps a public shove across sync and redeal without exposing the read', function () {
    $this->freezeTime();
    $host = User::factory()->create();
    $route = 'games.lieng.rooms.';
    $code = $this->actingAs($host)->postJson(route($route.'create'), [
        'name' => 'Bàn Liêng', 'public' => false, 'stake' => 100,
    ])->assertCreated()->json('code');
    $this->postJson(route($route.'bots', $code), ['count' => 1])->assertOk();
    $this->postJson(route($route.'ready', $code), ['ready' => true, 'stake' => 100])->assertOk();
    $id = $this->postJson(route($route.'deal', $code))->assertOk()->json('game.id');
    $room = LiengRoom::where('code', $code)->sole();
    $s = $room->hand;
    $s['dealer'] = $s['turn'] = 0;
    unset($s['botAt']);
    $room->update(['hand' => $s]);
    $this->postJson(route($route.'move', $code), [
        'id' => $id, 'version' => 0, 'action' => 'raise', 'amount' => 9900,
    ])->assertOk()->assertJsonPath('game.seats.0.action', 'all-in');
    $this->travel(1)->second();
    $sync = route($route.'sync', $code);
    $this->postJson($sync)->assertOk()->assertJsonPath('room.status', 'finished');
    $this->travel(Hand::BETWEEN_SECONDS)->seconds();
    // After a gap, one sync re-establishes presence before automatic dealing.
    $this->postJson($sync)->assertOk()->assertJsonPath('room.status', 'finished');
    $this->postJson($sync)->assertOk()->assertJsonPath('room.status', 'playing')->assertJsonMissingPath('game.seats.0.shoveRate');
    $this->postJson($sync)->assertOk()->assertJsonMissingPath('game.seats.0.shoveRate');
    expect($room->refresh()->hand['id'])->not->toBe($id)
        ->and($room->hand['seats'][0]['shoveRate'])->toBe(0.5);
});

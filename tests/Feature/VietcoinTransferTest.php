<?php

use App\Arcade\Vietcoin;
use App\Models\User;
use App\Models\VietcoinAccount;
use App\Models\VietcoinEntry;
use App\Models\VietcoinTransfer;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    User::factory()->create(['is_admin' => true, 'vietcoin_balance' => Vietcoin::ADMIN_OPENING_BALANCE]);
});

test('wallets have stable unique account numbers and closed numbers stay reserved', function () {
    [$first, $second] = User::factory()->count(2)->create();
    $number = VietcoinAccount::numberFor($first->id);
    $other = VietcoinAccount::numberFor($second->id);
    expect($number)->toMatch('/^[0-9]{12}$/')->not->toBe($other);

    $this->actingAs($first)->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page
        ->where('account.accountNumber', $number)->where('account.userId', $first->id));

    $first->delete();
    $this->assertDatabaseHas('vietcoin_accounts', ['number' => $number, 'user_id' => null]);
});

test('transfers record both accounts with one reference and retries never move the money again', function () {
    [$sender, $recipient, $stranger] = User::factory()->count(3)->create();
    $source = VietcoinAccount::numberFor($sender->id);
    $destination = VietcoinAccount::numberFor($recipient->id);
    $payload = ['account' => $destination, 'amount' => 1737, 'note' => 'Gửi bạn tiền thi đấu'];

    $preview = $this->actingAs($sender)->postJson(route('vietcoin.transfer.preview'), $payload)
        ->assertOk()->assertJsonPath('recipient.name', $recipient->name)
        ->assertJsonPath('recipient.accountNumber', $destination)->assertJsonPath('recipient.userId', $recipient->id)
        ->assertJsonMissingPath('recipient.email')->json();
    $this->assertDatabaseCount('vietcoin_entries', 0);
    $payload['requestId'] = $preview['requestId'];

    $reference = $this->postJson(route('vietcoin.transfer.send'), $payload)
        ->assertOk()->assertJsonPath('walletBalance', 8263)->json('reference');
    $this->postJson(route('vietcoin.transfer.send'), $payload)
        ->assertOk()->assertJsonPath('reference', $reference)->assertJsonPath('walletBalance', 8263);
    $this->postJson(route('vietcoin.transfer.send'), array_replace($payload, ['amount' => 1738]))
        ->assertConflict();

    expect($sender->refresh()->vietcoin_balance)->toBe(8263)
        ->and($recipient->refresh()->vietcoin_balance)->toBe(11737);
    $this->assertDatabaseCount('vietcoin_transfers', 1);
    $this->assertDatabaseCount('vietcoin_entries', 2);

    $recipientName = $recipient->name;
    $recipient->update(['name' => 'Đổi tên sau khi nhận']);
    $this->get(route('vietcoin.index', ['direction' => 'out']))->assertInertia(fn (Assert $page) => $page
        ->has('entries', 1)
        ->where('entries.0.reference', $reference)->where('entries.0.kind', 'transfer')
        ->where('entries.0.delta', -1737)->where('entries.0.balanceAfter', 8263)
        ->where('entries.0.from.userId', $sender->id)->where('entries.0.from.accountNumber', $source)
        ->where('entries.0.to.userId', $recipient->id)->where('entries.0.to.accountNumber', $destination)
        ->where('entries.0.to.name', $recipientName)->where('entries.0.note', $payload['note']));
    $this->get(route('vietcoin.index', ['direction' => 'in']))->assertInertia(fn (Assert $page) => $page->has('entries', 0));

    $this->actingAs($recipient)->get(route('vietcoin.index', ['direction' => 'in']))->assertInertia(fn (Assert $page) => $page
        ->has('entries', 1)->where('entries.0.reference', $reference)
        ->where('entries.0.delta', 1737)->where('entries.0.balanceAfter', 11737)
        ->where('entries.0.from.userId', $sender->id)->where('entries.0.to.userId', $recipient->id));
    $this->actingAs($stranger)->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page->has('entries', 0));
});

test('transfer validation protects sender funds, rejects self transfers and rechecks the balance at confirmation', function () {
    [$sender, $recipient] = User::factory()->count(2)->create();
    $own = VietcoinAccount::numberFor($sender->id);
    $destination = VietcoinAccount::numberFor($recipient->id);
    $preview = route('vietcoin.transfer.preview');
    $send = route('vietcoin.transfer.send');
    $valid = ['account' => $destination, 'amount' => 4000];
    $this->postJson($preview, $valid)->assertUnauthorized();
    $this->postJson($send, $valid + ['requestId' => (string) Str::uuid()])->assertUnauthorized();

    $this->actingAs($sender);
    foreach ([$own, '000000000000', '123'] as $invalid) {
        $this->postJson($preview, ['account' => $invalid, 'amount' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('account');
    }
    foreach ([0, -1, 1.5, '2', 10001] as $invalid) {
        $this->postJson($send, ['account' => $destination, 'amount' => $invalid, 'requestId' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
    }

    $requestId = $this->postJson($preview, $valid)->assertOk()->json('requestId');
    $this->postJson(route('games.chess.start'), ['mode' => 'computer', 'color' => 'w', 'stake' => 6500])->assertOk();
    $this->postJson($send, $valid + ['requestId' => $requestId])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');

    expect($recipient->refresh()->vietcoin_balance)->toBe(10000);
    expect($sender->refresh()->vietcoin_balance)->toBe(3500);
    expect(VietcoinTransfer::query()->count())->toBe(0);
    expect(VietcoinEntry::query()->where('kind', 'transfer')->count())->toBe(0);
});

test('statement pages expose older records and wager references without showing another wallet history', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    for ($index = 1; $index <= 21; $index++) {
        VietcoinEntry::query()->create([
            'user_id' => $user->id, 'event_key' => 'guest:'.Str::uuid(),
            'kind' => 'guest_win', 'game' => 'xiangqi', 'delta' => 1, 'balance_after' => 10000 + $index,
        ]);
    }
    $match = $this->postJson(route('games.chess.start'), ['mode' => 'computer', 'color' => 'w', 'stake' => 800])
        ->assertOk()->json('game.id');

    $first = $this->get(route('vietcoin.index'))->assertInertia(fn (Assert $page) => $page
        ->has('entries', 20)
        ->where('entries.0.kind', 'hold')->where('entries.0.matchId', $match)
        ->where('entries.0.from.userId', $user->id)->where('entries.0.to.name', 'Quỹ cược')
        ->where('statement.previous', null)->whereType('statement.next', 'string'));
    $next = data_get($first->viewData('page'), 'props.statement.next');
    $this->get($next)->assertInertia(fn (Assert $page) => $page->has('entries', 2)
        ->where('statement.next', null)->whereType('statement.previous', 'string'));
});

<?php

use App\Session\GameSessionHandler;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

test('a late account or room poll cannot overwrite a newer session', function (string $name) {
    $this->freezeTime();
    $id = Str::random(40);
    request()->cookies->set(config('session.cookie'), $id);
    request()->setRouteResolver(fn () => (new Route('GET', '/', fn () => null))->name($name));
    $handler = Session::driver('database')->getHandler();
    expect($handler)->toBeInstanceOf(GameSessionHandler::class);
    $row = DB::table('sessions')->where('id', $id);
    $row->insert(['id' => $id, 'payload' => base64_encode('before'), 'last_activity' => now()->timestamp]);
    expect($handler->read($id))->toBe('before');
    $row->update(['payload' => base64_encode('after')]);
    DB::enableQueryLog();
    $handler->write($id, 'stale');
    expect(DB::getQueryLog())->toBeEmpty();
    DB::disableQueryLog();

    $this->travel(61)->seconds();
    $handler->write($id, 'stale');
    expect($row->value('payload'))->toBe(base64_encode('after'))
        ->and($row->value('last_activity'))->toEqual(now()->timestamp);
    $row->delete();
    $handler->write($id, 'stale');
    expect($row->exists())->toBeFalse();
})->with(['session.account', 'games.chess.rooms.sync', 'games.lieng.rooms.sync', 'vietcoin.heartbeat']);

test('new sessions skip the lookup but rotations and ordinary game actions still save state', function () {
    $handler = Session::driver('database')->getHandler();
    $id = Str::random(40);
    DB::enableQueryLog();
    expect($handler->read($id))->toBe('');
    $handler->write($id, 'first visit');
    expect(DB::getQueryLog())->toHaveCount(1);
    DB::disableQueryLog();

    request()->cookies->set(config('session.cookie'), $id);
    expect($handler->read($id))->toBe('first visit');
    $handler->write($id, 'move');
    expect($handler->read($id))->toBe('move');
    $handler->destroy($id);
    $handler->setExists(false);
    $next = Str::random(40);
    $handler->write($next, 'new login');
    expect($handler->read($id))->toBe('')
        ->and($handler->read($next))->toBe('new login');
});

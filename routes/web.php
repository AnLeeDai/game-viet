<?php

use App\Arcade\Vietcoin;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminEventsController;
use App\Http\Controllers\ArcadeController;
use App\Http\Controllers\ChessController;
use App\Http\Controllers\ChessRoomController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LiengController;
use App\Http\Controllers\LiengRoomController;
use App\Http\Controllers\PoolController;
use App\Http\Controllers\PoolRoomController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\UiLibraryController;
use App\Http\Controllers\VietcoinController;
use App\Http\Controllers\XiangqiController;
use App\Http\Controllers\XiangqiRoomController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

Route::get('/', [ArcadeController::class, 'index'])->name('home');
Route::get('/session/account', fn (Request $request) => response()->json([
    'user' => $request->user(),
    'vietcoinBalance' => $request->user() === null ? null : app(Vietcoin::class)->available($request->user()),
], headers: ['Cache-Control' => 'private, no-store']))->name('session.account');
Route::get('/game-online', [ArcadeController::class, 'index'])
    ->defaults('catalogue', true)
    ->name('games.index');
Route::get('/game-online/{game}', [ChessController::class, 'show'])
    ->where('game', 'co-vua')->name('games.play')->block(10, 5);
Route::prefix('/game-online/co-vua')->name('games.chess.')->group(function () {
    Route::post('/new', [ChessController::class, 'start'])->name('start')->block(10, 5);
    Route::post('/move', [ChessController::class, 'move'])->name('move')->block(10, 5);
    Route::post('/resign', [ChessController::class, 'resign'])->name('resign')->block(10, 5);
    Route::prefix('phong')->name('rooms.')->middleware('auth')->controller(ChessRoomController::class)->group(function () {
        Route::get('/', 'index')->name('index')->block(10, 5);
        Route::post('/', 'create')->name('create')->middleware('throttle:12,1')->block(10, 5);
        Route::post('/vao', 'join')->name('join')->middleware('throttle:30,1')->block(10, 5);
        Route::prefix('{code}')->where(['code' => '[A-Z0-9]{8}'])->group(function () {
            Route::get('/', 'show')->name('show')->block(10, 5);
            Route::get('/sync', 'sync')->name('sync');
            Route::post('/move', 'move')->name('move')->block(10, 5);
            Route::post('/resign', 'resign')->name('resign')->block(10, 5);
            Route::post('/close', 'close')->name('close')->block(10, 5);
            Route::post('/rematch', 'rematch')->name('rematch')->block(10, 5);
            Route::post('/ready', 'ready')->name('ready')->block(10, 5);
            Route::post('/leave', 'leave')->name('leave')->block(10, 5);
        });
    });
});
Route::prefix('/game-online/bi-a')->name('games.pool.')->group(function () {
    Route::get('/', [PoolController::class, 'show'])->name('play')->block(10, 5);
    Route::post('/new', [PoolController::class, 'start'])->name('start')->block(10, 5);
    Route::post('/shot', [PoolController::class, 'shot'])->name('shot')->block(10, 5);
    Route::post('/computer', [PoolController::class, 'computer'])->name('computer')->block(10, 5);
    Route::post('/resign', [PoolController::class, 'resign'])->name('resign')->block(10, 5);
    Route::prefix('phong')->name('rooms.')->middleware('auth')->controller(PoolRoomController::class)->group(function () {
        Route::get('/', 'index')->name('index')->block(10, 5);
        Route::post('/', 'create')->name('create')->middleware('throttle:12,1')->block(10, 5);
        Route::post('/vao', 'join')->name('join')->middleware('throttle:30,1')->block(10, 5);
        Route::prefix('{code}')->where(['code' => '[A-Z0-9]{8}'])->group(function () {
            Route::get('/', 'show')->name('show')->block(10, 5);
            Route::get('/sync', 'sync')->name('sync');
            Route::post('/shot', 'shot')->name('shot')->block(10, 5);
            Route::post('/resign', 'resign')->name('resign')->block(10, 5);
            Route::post('/close', 'close')->name('close')->block(10, 5);
            Route::post('/rematch', 'rematch')->name('rematch')->block(10, 5);
            Route::post('/ready', 'ready')->name('ready')->block(10, 5);
            Route::post('/leave', 'leave')->name('leave')->block(10, 5);
        });
    });
});
Route::prefix('/game-online/co-tuong')->name('games.xiangqi.')->group(function () {
    Route::get('/', [XiangqiController::class, 'show'])->name('play')->block(10, 5);
    Route::post('/new', [XiangqiController::class, 'start'])->name('start')->block(10, 5);
    Route::post('/move', [XiangqiController::class, 'move'])->name('move')->block(10, 5);
    Route::post('/resign', [XiangqiController::class, 'resign'])->name('resign')->block(10, 5);
    Route::prefix('phong')->name('rooms.')->middleware('auth')->controller(XiangqiRoomController::class)->group(function () {
        Route::get('/', 'index')->name('index')->block(10, 5);
        Route::post('/', 'create')->name('create')->middleware('throttle:12,1')->block(10, 5);
        Route::post('/vao', 'join')->name('join')->middleware('throttle:30,1')->block(10, 5);
        Route::prefix('{code}')->where(['code' => '[A-Z0-9]{8}'])->group(function () {
            Route::get('/', 'show')->name('show')->block(10, 5);
            Route::get('/sync', 'sync')->name('sync');
            Route::post('/move', 'move')->name('move')->block(10, 5);
            Route::post('/resign', 'resign')->name('resign')->block(10, 5);
            Route::post('/close', 'close')->name('close')->block(10, 5);
            Route::post('/rematch', 'rematch')->name('rematch')->block(10, 5);
            Route::post('/ready', 'ready')->name('ready')->block(10, 5);
            Route::post('/leave', 'leave')->name('leave')->block(10, 5);
        });
    });
});
foreach (['lieng', 'phom', 'poker'] as $game) {
    Route::prefix('/game-online/'.$game)->name('games.'.$game.'.')->group(function () {
        Route::get('/', [LiengController::class, 'show'])->name('play')->block(10, 5);
        Route::post('/new', [LiengController::class, 'start'])->name('start')->block(10, 5);
        Route::post('/act', [LiengController::class, 'act'])->name('act')->block(10, 5);
        Route::post('/next', [LiengController::class, 'next'])->name('next')->block(10, 5);
        Route::post('/leave', [LiengController::class, 'leave'])->name('leave')->block(10, 5);
        Route::prefix('phong')->name('rooms.')->middleware('auth')->controller(LiengRoomController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'create')->name('create')->middleware('throttle:12,1,lieng-create');
            Route::post('/vao', 'join')->name('join')->middleware('throttle:30,1,lieng-join');
            Route::prefix('{code}')->where(['code' => '[A-Z0-9]{8}'])->group(function () {
                Route::get('/', 'show')->name('show');
                Route::post('/sync', 'sync')->name('sync');
                Route::post('/ready', 'ready')->name('ready');
                Route::post('/deal', 'deal')->name('deal');
                Route::post('/move', 'move')->name('move');
                Route::post('/leave', 'leave')->name('leave');
                Route::post('/propose', 'propose')->name('propose');
                Route::post('/vote', 'vote')->name('vote');
                Route::post('/request-stake', 'requestStake')->name('request-stake');
                Route::post('/bots', 'bots')->name('bots');
                Route::post('/kick', 'kick')->name('kick');
                Route::post('/loan', 'loan')->name('loan');
                Route::post('/loan-reply', 'loanReply')->name('loan-reply');
                Route::post('/loan-request', 'requestLoan')->name('loan-request');
            });
        });
    });
}
Route::prefix('vietcoin')->name('vietcoin.')->middleware('auth')->controller(VietcoinController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/giu-ban', 'heartbeat')->name('heartbeat')->block(10, 5);
    Route::post('/roi-ban', 'exitSolo')->name('exit-solo')->block(10, 5);
    Route::post('/nhan-thuong', 'claim')->name('claim')->block(10, 5);
    Route::post('/chuyen-khoan/kiem-tra', 'previewTransfer')->name('transfer.preview')->middleware('throttle:20,1,vietcoin-preview');
    Route::post('/chuyen-khoan', 'transfer')->name('transfer.send')->middleware('throttle:20,1,vietcoin-transfer');
    Route::post('/lieng-loans/{loan}/repay', 'repayLiengLoan')->whereUuid('loan')->name('lieng-loans.repay')->middleware('throttle:20,1,vietcoin-loan');
});
Route::get('/ui-libarary', UiLibraryController::class)->name('ui-libarary');

Route::middleware(['auth', 'can:manage-users'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [AdminController::class, 'index'])->name('index');
    Route::get('/cap-nhat', AdminEventsController::class)->name('events');
    Route::get('/giao-dich', [AdminController::class, 'journal'])->name('journal');
    Route::post('/audit', [AdminController::class, 'audit'])->name('audit')->middleware('throttle:3,1,vietcoin-audit');
    Route::patch('/users/{user}/access', [AdminController::class, 'access'])->name('access');
});

Route::prefix('{current_team}')
    ->middleware(['auth', ...(Features::enabled(Features::emailVerification()) ? ['verified'] : []), EnsureTeamMembership::class])
    ->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');
    });

Route::middleware(['auth'])->group(function () {
    Route::post('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
    Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'decline'])->name('invitations.decline');
});

require __DIR__.'/settings.php';

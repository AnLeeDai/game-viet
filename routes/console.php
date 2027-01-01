<?php

use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Lieng\Loans;
use App\Lieng\Rooms;
use App\Models\ChessRoom;
use App\Models\ChessRoomPresence;
use App\Models\TeamInvitation;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Schedule;

DevCommands::artisan('schedule:work', 'scheduler');

// Render terminates the container's process group on deploy. Avoid checking
// PostgreSQL for pause/interrupt signals every 100 ms for each recurring task.
if (getenv('RENDER') === 'true') {
    Illuminate\Console\Scheduling\Schedule::withoutInterruptionPolling();
}

// Sub-minute events wait for the clock to advance. Scheduler tests freeze it.
if (! app()->runningUnitTests()) {
    // Avoid starting a separate PHP/Laravel process every ten seconds.
    Schedule::call(fn () => (new ChessRoom)->pruneAll())
        ->everyTenSeconds()->name('chess:prune-rooms')->onOneServer()->withoutOverlapping();

    Schedule::call(fn () => app(Rooms::class)->prune())
        ->everyTenSeconds()->name('lieng:prune')->onOneServer()->withoutOverlapping();

    Schedule::call(fn () => VietcoinAccountant::collectExpired())->everyMinute()->name('vietcoin:collect-bots')->onOneServer()->withoutOverlapping(2);

    Schedule::call(fn () => app(Vietcoin::class)->retireInactiveSolo())
        ->everyMinute()->name('vietcoin:retire-solo')->onOneServer()->withoutOverlapping(2);

    Schedule::call(fn () => app(Vietcoin::class)->reconcileLieng())
        ->everyTenSeconds()->name('lieng:reconcile')->onOneServer()->withoutOverlapping(2);

    Schedule::call(fn () => app(Loans::class)->collectPending())
        ->everyTenSeconds()->name('vietcoin:collect-loans')->onOneServer()->withoutOverlapping();

    Schedule::call(fn () => app(Vietcoin::class)->reconcile())
        ->everyTenSeconds()->name('vietcoin:reconcile')->onOneServer()->withoutOverlapping(2);
}

Schedule::call(fn () => app(VietcoinAccountant::class)->audit())
    ->everyFiveMinutes()->name('vietcoin:audit')->onOneServer()->withoutOverlapping(5);

Schedule::call(fn () => ChessRoomPresence::query()->where('expires_at', '<=', now()->subMinutes(5))->delete())
    ->everyFiveMinutes()->name('chess:prune-presences')->onOneServer();

Schedule::call(function () {
    TeamInvitation::query()
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();
})->daily()->description('Delete expired team invitations');

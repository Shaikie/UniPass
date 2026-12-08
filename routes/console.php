<?php

use App\Jobs\ExpireReservations;
use App\Jobs\ExpireSeatHolds;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new ExpireReservations())->everyMinute()->withoutOverlapping();
Schedule::job(new ExpireSeatHolds())->everyMinute()->withoutOverlapping();

Artisan::command('reservations:expire', function () {
    dispatch_sync(new ExpireReservations());
    $this->info('Expired stale reservations.');
})->purpose('Release expired ticket reservations');

Artisan::command('seats:expire', function () {
    dispatch_sync(new ExpireSeatHolds());
    $this->info('Expired stale seat holds.');
})->purpose('Release expired seat holds');

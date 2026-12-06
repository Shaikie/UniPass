<?php

use App\Jobs\ExpireReservations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new ExpireReservations())->everyMinute()->withoutOverlapping();

Artisan::command('reservations:expire', function () {
    dispatch_sync(new ExpireReservations());
    $this->info('Expired stale reservations.');
})->purpose('Release expired ticket reservations');

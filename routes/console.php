<?php

use App\Domain\Organizations\PilotRoles;
use App\Jobs\ExpireReservations;
use App\Jobs\ExpireSeatHolds;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new ExpireReservations)->everyMinute()->withoutOverlapping();
Schedule::job(new ExpireSeatHolds)->everyMinute()->withoutOverlapping();

Artisan::command('reservations:expire', function () {
    dispatch_sync(new ExpireReservations);
    $this->info('Expired stale reservations.');
})->purpose('Release expired ticket reservations');

Artisan::command('seats:expire', function () {
    dispatch_sync(new ExpireSeatHolds);
    $this->info('Expired stale seat holds.');
})->purpose('Release expired seat holds');

Artisan::command('unipass:enroll {organization} {email} {--role=}', function () {
    $organization = DB::table('organizations')->where('slug', $this->argument('organization'))->where('status', 'active')->value('id');
    $user = User::where('email', $this->argument('email'))->first();
    $role = $this->option('role');
    if (! $organization || ! $user || ($role && (! $user->hasVerifiedEmail() || ! isset(PilotRoles::PERMISSIONS[$role])))) {
        $this->error('Use an active organization and a registered user. A role requires a verified email and a supported role name.');

        return 1;
    }

    DB::transaction(function () use ($organization, $user, $role) {
        DB::table('memberships')->updateOrInsert(
            ['organization_id' => $organization, 'user_id' => $user->id],
            ['status' => 'active', 'updated_at' => now()],
        );
        if ($role) {
            PilotRoles::grant($organization, $user->id, $role);
        }
    });
    $this->info('Membership and any requested pilot role are active.');

    return 0;
})->purpose('Enroll a registered user and optionally grant an organization-scoped pilot role');

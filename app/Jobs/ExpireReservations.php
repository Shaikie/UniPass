<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

class ExpireReservations implements ShouldQueue
{
    public function handle(): void
    {
        DB::table('reservations')->where('status', 'held')->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
    }
}

<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

class ExpireReservations implements ShouldQueue
{
    public function handle(): void
    {
        DB::table('reservations')->whereIn('status', ['held', 'payment_held'])->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
    }
}

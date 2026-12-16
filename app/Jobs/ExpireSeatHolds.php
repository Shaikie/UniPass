<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

class ExpireSeatHolds implements ShouldQueue
{
    public function handle(): void
    {
        DB::table('seat_holds')->where('status', 'held')->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
    }
}

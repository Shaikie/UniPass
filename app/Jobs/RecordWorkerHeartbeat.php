<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;

final class RecordWorkerHeartbeat implements ShouldQueue
{
    public function handle(): void
    {
        Cache::put('unipass:health:worker', now()->getTimestamp(), now()->addMinutes(10));
    }
}

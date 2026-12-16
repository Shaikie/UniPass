<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

final class RuntimeReadinessController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::select('SELECT 1');
            $connections = [];
            $cache = config('cache.default');
            if (config("cache.stores.$cache.driver") === 'redis') {
                $connections[] = config("cache.stores.$cache.connection", 'cache');
            }
            $queue = config('queue.default');
            if (config("queue.connections.$queue.driver") === 'redis') {
                $connections[] = config("queue.connections.$queue.connection", 'default');
            }
            if (config('session.driver') === 'redis') {
                $connections[] = config('session.connection') ?: config('cache.stores.redis.connection', 'cache');
            }
            foreach (array_unique($connections) as $connection) {
                $pong = Redis::connection($connection)->ping();
                if ($pong !== true && ! in_array(strtoupper((string) $pong), ['PONG', '+PONG', '1'], true)) {
                    throw new \RuntimeException('Dependency is not ready.');
                }
            }
        } catch (\Throwable) {
            return response()->json(['status' => 'unavailable'], 503, ['Cache-Control' => 'no-store']);
        }

        return response()->json(['status' => 'ready'], 200, ['Cache-Control' => 'no-store']);
    }
}

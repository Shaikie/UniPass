<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

it('returns only a coarse readiness status and never leaks connection details', function () {
    config(['cache.default' => 'array', 'queue.default' => 'sync', 'session.driver' => 'array']);
    DB::shouldReceive('select')->once()->with('SELECT 1')->andReturn([1]);
    Redis::shouldReceive('connection')->never();
    $this->getJson('/ready')->assertOk()->assertExactJson(['status' => 'ready'])->assertHeader('Cache-Control', 'no-store, private');

    DB::shouldReceive('select')->once()->with('SELECT 1')->andThrow(new RuntimeException('private-database-name'));
    $this->getJson('/ready')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
});

it('requires Redis when queue or cache are configured to depend on it', function () {
    config(['cache.default' => 'redis', 'cache.stores.redis.connection' => 'cache', 'queue.default' => 'redis',
        'queue.connections.redis.connection' => 'default', 'session.driver' => 'array']);
    DB::shouldReceive('select')->once()->with('SELECT 1')->andReturn([1]);
    Redis::shouldReceive('connection')->once()->with('cache')->andReturn(new class
    {
        public function ping(): string
        {
            return 'PONG';
        }
    });
    Redis::shouldReceive('connection')->once()->with('default')->andThrow(new RuntimeException('private-redis-name'));
    $this->getJson('/ready')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
});

it('does not claim a fresh scheduler and worker on a synchronous queue', function () {
    config(['unipass.runtime_heartbeat' => true, 'queue.default' => 'sync']);
    $this->artisan('unipass:runtime-heartbeat')->assertExitCode(2);
});

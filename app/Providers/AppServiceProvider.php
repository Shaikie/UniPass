<?php

namespace App\Providers;

use App\Domain\Organizations\TenantContext;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Payments\SandboxGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->bind(PaymentGateway::class, SandboxGateway::class);
    }

    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by(strtolower((string) $request->input('email')).'|'.$request->ip()));
        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute(30)->by((string) ($request->user()?->id ?: $request->ip())));
        RateLimiter::for('partners', function (Request $request) {
            return [Limit::perMinute(240)->by('ip:'.$request->ip()), Limit::perMinute(60)->by('credential:'.hash('sha256', (string) $request->bearerToken()))];
        });
        RateLimiter::for('scan', fn (Request $request) => Limit::perMinute(120)->by((string) ($request->user()?->id ?: $request->ip())));
    }
}

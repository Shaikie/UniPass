<?php

namespace App\Providers;

use App\Domain\Notifications\DisabledNoticeChannel;
use App\Domain\Organizations\TenantContext;
use App\Domain\Partners\PartnerWebhooks;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Payments\SandboxGateway;
use App\Models\Event;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // UniPass owns the login and recovery routes; do not register parallel package endpoints.
        Fortify::ignoreRoutes();
        $this->app->scoped(TenantContext::class);
        $this->app->bind(PaymentGateway::class, SandboxGateway::class);
        $this->app->bind('unipass.notice.sms', DisabledNoticeChannel::class);
        $this->app->bind('unipass.notice.push', DisabledNoticeChannel::class);
    }

    public function boot(): void
    {
        Event::updated(function (Event $event): void {
            if ($event->wasChanged('status') && in_array($event->status, ['published', 'registration_open'], true)) {
                app(PartnerWebhooks::class)->queue($event);
            }
        });
        RateLimiter::for('mfa', function (Request $request) {
            $id = $request->user()?->id ?? $request->session()->get('mfa_login.id');

            return [Limit::perMinute(30)->by('ip:'.$request->ip()), Limit::perMinute(5)->by('account:'.($id ?? $request->ip()))];
        });
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by(strtolower((string) $request->input('email')).'|'.$request->ip()));
        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute(30)->by((string) ($request->user()?->id ?: $request->ip())));
        RateLimiter::for('partners', function (Request $request) {
            return [Limit::perMinute(240)->by('ip:'.$request->ip()), Limit::perMinute(60)->by('credential:'.hash('sha256', (string) $request->bearerToken()))];
        });
        RateLimiter::for('scan', fn (Request $request) => Limit::perMinute(120)->by((string) ($request->user()?->id ?: $request->ip())));
    }
}

<?php

use App\Http\Controllers\RuntimeReadinessController;
use App\Http\Middleware\BrowserSecurityHeaders;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireMfaSession;
use App\Http\Middleware\SetRequestLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up',
        then: fn () => Route::get('/ready', RuntimeReadinessController::class),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(BrowserSecurityHeaders::class);
        $middleware->validateCsrfTokens(except: ['api/sandbox/webhooks/contributions', 'api/sandbox/webhooks/tickets']);
        $middleware->encryptCookies(except: ['unipass_language']);
        $middleware->web(prepend: [SetRequestLocale::class], append: [RequireMfaSession::class, HandleInertiaRequests::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {})
    ->create();

<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireMfaSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: ['api/sandbox/webhooks/contributions', 'api/sandbox/webhooks/tickets']);
        $middleware->web(append: [RequireMfaSession::class, HandleInertiaRequests::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {})
    ->create();

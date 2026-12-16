<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SetRequestLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        // This cookie holds only a display preference, never authentication data.
        $locale = $request->cookie('unipass_language') === 'sw' ? 'sw' : 'en';
        app()->setLocale($locale);

        return $next($request);
    }
}

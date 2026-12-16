<?php

namespace App\Http\Middleware;

use App\Http\Controllers\MfaController;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireMfaSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->mfa_enabled_at || (int) $request->session()->get(MfaController::RECENT) === (int) $user->id) {
            return $next($request);
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($request->expectsJson()) {
            return response()->json(['message' => __('Sign in with two-step verification to continue.')], 401);
        }

        return redirect()->guest(route('login'));
    }
}

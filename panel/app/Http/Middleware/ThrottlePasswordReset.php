<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Throttle password reset link requests per IP (Fortify ships no built-in
 * limiter for POST /forgot-password).
 */
final class ThrottlePasswordReset
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->routeIs('password.email')) {
            $key = 'password-reset:'.$request->ip();

            if (RateLimiter::tooManyAttempts($key, 5)) {
                abort(429);
            }

            RateLimiter::hit($key, 60);
        }

        return $next($request);
    }
}

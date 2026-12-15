<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pin generated URLs (password resets, email verifications, signed console links)
 * to APP_URL on every HTTP request so untrusted Host headers cannot poison them,
 * without affecting CLI route generation (Wayfinder).
 */
final class ForceAppUrl
{
    public function handle(Request $request, Closure $next): Response
    {
        $appUrl = config('app.url');

        if (is_string($appUrl) && $appUrl !== '') {
            URL::forceRootUrl(rtrim($appUrl, '/'));
        }

        return $next($request);
    }
}

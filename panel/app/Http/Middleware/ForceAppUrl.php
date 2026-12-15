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
        $parts = is_string($appUrl) ? parse_url($appUrl) : false;
        $trustedHost = is_array($parts) && is_string($parts['host'] ?? null) ? $parts['host'] : null;

        if ($trustedHost !== null && $trustedHost !== '' && strcasecmp($request->getHost(), $trustedHost) !== 0) {
            URL::forceRootUrl(rtrim((string) $appUrl, '/'));
            URL::forceScheme(is_string($parts['scheme'] ?? null) ? $parts['scheme'] : null);
        } else {
            URL::forceRootUrl(null);
            URL::forceScheme(null);
        }

        return $next($request);
    }
}

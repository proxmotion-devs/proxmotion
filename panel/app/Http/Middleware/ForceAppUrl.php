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
        $trustedHost = is_string($appUrl) ? parse_url($appUrl, PHP_URL_HOST) : null;

        if (is_string($trustedHost) && $trustedHost !== '' && strcasecmp($request->getHost(), $trustedHost) !== 0) {
            URL::forceRootUrl(rtrim((string) $appUrl, '/'));
        } else {
            URL::forceRootUrl(null);
        }

        return $next($request);
    }
}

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
 *
 * Runs after TrustProxies, so a request a trusted proxy forwarded is compared by the
 * scheme, host and port the client used; any difference from APP_URL pins it.
 */
final class ForceAppUrl
{
    public function handle(Request $request, Closure $next): Response
    {
        $appUrl = config('app.url');
        $trusted = is_string($appUrl) ? self::origin($appUrl) : null;

        if ($trusted !== null && $trusted !== self::requestOrigin($request)) {
            URL::forceRootUrl(rtrim((string) $appUrl, '/'));
            URL::forceScheme($trusted['scheme']);
        } else {
            URL::forceRootUrl(null);
            URL::forceScheme(null);
        }

        return $next($request);
    }

    /**
     * @return array{scheme: string, host: string, port: int}|null
     */
    private static function origin(string $url): ?array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! is_string($parts['host'] ?? null) || $parts['host'] === '') {
            return null;
        }

        $scheme = strtolower(is_string($parts['scheme'] ?? null) ? $parts['scheme'] : 'http');

        return [
            'scheme' => $scheme,
            'host' => strtolower($parts['host']),
            'port' => (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)),
        ];
    }

    /**
     * @return array{scheme: string, host: string, port: int}
     */
    private static function requestOrigin(Request $request): array
    {
        $scheme = strtolower($request->getScheme());

        return [
            'scheme' => $scheme,
            'host' => strtolower($request->getHost()),
            'port' => (int) ($request->getPort() ?? ($scheme === 'https' ? 443 : 80)),
        ];
    }
}

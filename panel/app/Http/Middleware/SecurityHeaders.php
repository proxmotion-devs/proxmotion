<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every page, also where no nginx of the installers is in
 * front (the development server, an administrator's own proxy). Headers a
 * response already has are kept: a page may set its own.
 */
final class SecurityHeaders
{
    /** @var array<string, string> */
    public const array HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        // The panel never shows itself in a frame of another site (clickjacking).
        'X-Frame-Options' => 'SAMEORIGIN',
        // The Referer only to the panel itself: redirects back to the page an action came from
        // need it, other sites never see the panel's addresses (signed console links included).
        'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        'Cross-Origin-Opener-Policy' => 'same-origin',
        // Enforced baseline CSP compatible with Vite, Monaco, Reverb and noVNC; static upload routes set stricter CSP.
        'Content-Security-Policy' => "base-uri 'self'; frame-ancestors 'self'; object-src 'none'; form-action 'self'",
    ];

    /** A year; only over HTTPS, where browsers take it into account. */
    public const string HSTS = 'max-age=31536000';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // Observe stricter script restrictions in browsers while the compatible baseline is enforced.
        if (! $response->headers->has('Content-Security-Policy-Report-Only')) {
            $response->headers->set('Content-Security-Policy-Report-Only', implode('; ', [
                "default-src 'self'",
                "script-src 'self' 'nonce-{$nonce}' 'strict-dynamic'",
                "connect-src 'self' ws: wss:",
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data: blob:",
                "font-src 'self' data:",
                "worker-src 'self' blob:",
                "object-src 'none'",
                "base-uri 'self'",
            ]));
        }

        // isSecure() believes X-Forwarded-Proto only from TRUSTED_PROXIES.
        if ($request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', self::HSTS);
        }

        return $response;
    }
}

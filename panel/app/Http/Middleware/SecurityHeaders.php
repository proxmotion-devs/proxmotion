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

        // Enforced: only scripts carrying this response's nonce (and what they load) run.
        // Static upload routes set a stricter policy of their own, which is kept.
        if (! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', self::policy($nonce, self::devServer()));
        }

        // isSecure() believes X-Forwarded-Proto only from TRUSTED_PROXIES.
        if ($request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', self::HSTS);
        }

        return $response;
    }

    /**
     * The policy, compatible with Vite, Monaco, Reverb, noVNC and xterm.js. A running
     * Vite dev server (public/hot) is allowed for styles, fonts and images it serves.
     */
    public static function policy(string $nonce, ?string $devServer = null): string
    {
        $dev = $devServer === null ? '' : ' '.$devServer;

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' 'strict-dynamic'",
            "connect-src 'self' ws: wss:{$dev}",
            "style-src 'self' 'unsafe-inline'{$dev}",
            // https: for the icons administrators link to (docs/adr/0114).
            "img-src 'self' data: blob: https:{$dev}",
            "font-src 'self' data:{$dev}",
            "worker-src 'self' blob:",
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'self'",
            "form-action 'self'",
        ]);
    }

    /** The origin of a running Vite dev server, from public/hot (development only). */
    private static function devServer(): ?string
    {
        if (! Vite::isRunningHot()) {
            return null;
        }

        $url = trim((string) file_get_contents(public_path('hot')));
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])
            || ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }

        $host = str_contains($parts['host'], ':') && ! str_starts_with($parts['host'], '[')
            ? '['.$parts['host'].']' : $parts['host'];

        return $parts['scheme'].'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}

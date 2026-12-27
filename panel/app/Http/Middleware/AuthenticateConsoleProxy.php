<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Installation\HostSoftware;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only the console proxy service, which knows the shared secret, may call the
 * internal console endpoints.
 */
class AuthenticateConsoleProxy
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Only the internal server sends these paths as they are; a path behind
        // the front controller ("/index.php/internal/…") came through the public site.
        if (! str_starts_with($request->getRequestUri(), '/internal/')) {
            abort(404);
        }

        $secret = config('proxmotion.console.proxy_secret');
        $given = $request->header('X-Console-Proxy-Secret');

        if (! is_string($secret) || $secret === '') {
            abort(503, 'The console proxy secret is not configured.');
        }

        if (! is_string($given) || ! hash_equals($secret, $given)) {
            abort(401);
        }

        HostSoftware::proxySeen($request);

        return $next($request);
    }
}

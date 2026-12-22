<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Time\InternetClock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts the expiry of cookies back on this host's clock while the panel corrects
 * its own (docs/adr/0077). Laravel takes it from the corrected now(), but Symfony
 * counts Max-Age from time(): on a host three hours ahead every session cookie
 * would be over before it is sent, and nobody could sign in.
 */
final class HostTimeCookies
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $seconds = intdiv(InternetClock::offsetMs(), 1000);

        if ($seconds !== 0) {
            foreach ($response->headers->getCookies() as $cookie) {
                // 0: a cookie of the browser session has no end.
                if ($cookie->getExpiresTime() !== 0) {
                    $response->headers->setCookie($cookie->withExpires(max(1, $cookie->getExpiresTime() - $seconds)));
                }
            }
        }

        return $response;
    }
}

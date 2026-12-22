<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Access\PanelNetworks;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses every page of the staff panel, the sign-in pages included, to
 * addresses outside *Panel settings → Security → Panel access*
 * (docs/adr/0080). First in the web group: nothing of the session is read
 * for a refused request. The customer console stays open, since customers
 * come from anywhere with a signed link; the billing API, backup downloads,
 * images and /up are not in the web group.
 */
final class RestrictPanelNetworks
{
    /** Pages for customers. */
    private const array OPEN = ['console.link', 'console.show'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // The client's address as TRUSTED_PROXIES lets it be known.
        if ($request->routeIs(...self::OPEN) || PanelNetworks::allows($request->ip())) {
            return $next($request);
        }

        $message = __('This panel cannot be opened from your address (:address).', ['address' => (string) $request->ip()]);
        $headers = ['Cache-Control' => 'no-store'];

        return $request->expectsJson()
            ? response()->json(['message' => $message], 403, $headers)
            : response($message, 403, [...$headers, 'Content-Type' => 'text/plain; charset=UTF-8']);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;
use Illuminate\Session\Store;

/**
 * Remembers the pages an administrator saw, so `back()` returns to the page
 * an action came from even when the browser sends no Referer.
 *
 * Laravel remembers only plain GET requests: Inertia's page visits (sent with
 * X-Requested-With) were never remembered, while JSON requests without that
 * header were (the server page's statistics), so a redirect back without a
 * Referer led to the dashboard or to a JSON answer.
 */
class StartSession extends BaseStartSession
{
    /** Headers Inertia sends only with partial reloads of the same page. */
    private const array PARTIAL_HEADERS = ['X-Inertia-Partial-Data', 'X-Inertia-Partial-Except', 'X-Inertia-Partial-Component'];

    /**
     * @param  Store  $session
     */
    protected function storeCurrentUrl(Request $request, $session): void
    {
        if (! $request->isMethod('GET') || $request->route() === null || $request->prefetch() || $request->isPrecognitive()) {
            return;
        }

        if ($request->header('X-Inertia') !== null) {
            // A page visit; partial reloads (polling) stay on the page already remembered.
            if (array_filter(self::PARTIAL_HEADERS, $request->hasHeader(...)) !== []) {
                return;
            }
        } elseif ($request->ajax() || $request->wantsJson()) {
            return;
        }

        $session->setPreviousUrl($request->fullUrl());
        $session->setPreviousRoute($request->route()->getName());
    }
}

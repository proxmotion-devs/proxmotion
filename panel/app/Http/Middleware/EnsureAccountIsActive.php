<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a session whose account was disabled, or whose sessions were ended
 * meanwhile (docs/adr/0067 §2.9, §3): the session keeps the epoch it was
 * opened with, and a raised `users.session_epoch` signs it out.
 */
class EnsureAccountIsActive
{
    public const SESSION_KEY = 'session_epoch';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $epoch = $session->get(self::SESSION_KEY);

        // A session opened before epochs existed adopts the current one.
        if (! is_int($epoch)) {
            $session->put(self::SESSION_KEY, $epoch = (int) $user->session_epoch);
        }

        if ($user->isDisabled() || $epoch < (int) $user->session_epoch) {
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['message' => __('Your session has ended. Sign in again.')], 401)
                : redirect()->route('login')->with('status', __('Your session has ended. Sign in again.'));
        }

        return $next($request);
    }
}

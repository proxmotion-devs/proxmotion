<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Authorization\RoutePermissions;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Default deny for the admin panel (docs/adr/0067 §1.5): a route runs only
 * when RoutePermissions maps it and the user holds what it needs. It runs
 * before route model binding, so a refused user never learns whether a
 * record exists.
 */
class EnsurePermission
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(403);
        }

        // Read again on every request: a role changed meanwhile applies at once.
        $user->load('role');

        abort_unless(RoutePermissions::allows($request, $user->hasPermission(...)), 403);

        return $next($request);
    }
}

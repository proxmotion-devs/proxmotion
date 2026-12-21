<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Authorization\RoutePermissions;
use App\Models\AuditLog;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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

        if (! RoutePermissions::allows($request, $user->hasPermission(...))) {
            self::recordRefusal($request, $user);
            abort(403);
        }

        return $next($request);
    }

    /**
     * At most one `access.denied` per user, route and minute (docs/adr/0067
     * §5.3), so a page polling a refused route does not flood the log.
     */
    private static function recordRefusal(Request $request, User $user): void
    {
        $route = (string) $request->route()?->getName();

        if (! Cache::add('audit.denied.'.$user->id.'.'.$route, true, 60)) {
            return;
        }

        AuditLog::record('access.denied', $user, null, ['route' => $route, 'method' => $request->method()], $request->ip(), 'refused');
    }
}

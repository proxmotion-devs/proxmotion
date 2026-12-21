<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Access\AccessScope;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resource scopes for admin routes (docs/adr/0067 §2.5): runs after route
 * model binding and answers 404 for a bound record outside the
 * administrator's scope, so it looks like a missing one. It also makes the
 * scope the request's current one for the lists and figures it builds.
 */
class EnsureResourceScope
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $scope = $user instanceof User ? AccessScope::for($user) : AccessScope::everything();

        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            if ($parameter instanceof Model && ! $scope->allows($parameter)) {
                abort(404);
            }
        }

        return AccessScope::using($scope, fn (): Response => $next($request));
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Laravel's `throttle:N,M` keeps one counter per user for every route that
 * uses it, so the server page's polling (live figures every 10 s, app logs
 * every 2 s) used up the limit of actions such as moving or reinstalling a
 * server, which then answered 429. Each route gets its own counter here.
 * Named limiters (`throttle:api`) build their own keys and are not affected.
 */
class ThrottleRequestsPerRoute extends ThrottleRequests
{
    /**
     * @param  Request  $request
     */
    protected function resolveRequestSignature($request): string
    {
        $route = $request->route();
        $name = $route === null ? '' : ($route->getName() ?? $route->uri());

        return hash('sha256', $name.'|'.parent::resolveRequestSignature($request));
    }
}

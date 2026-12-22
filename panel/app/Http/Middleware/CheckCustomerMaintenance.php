<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Settings\CustomerMaintenance;
use App\Http\MaintenanceResponse;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CheckCustomerMaintenance
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $state = CustomerMaintenance::status();
        if (! $state['active']) {
            return $next($request);
        }

        $until = $state['until'];
        $retry = $until === null ? 60 : (int) ceil(now()->diffInSeconds(CarbonImmutable::parse($until)));

        return MaintenanceResponse::make($state['message'], $until, $retry);
    }
}

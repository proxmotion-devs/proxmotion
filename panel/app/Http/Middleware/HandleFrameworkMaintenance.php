<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\MaintenanceResponse;
use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** During upgrades the database may be unavailable. Never look up a token or panel settings here. */
final class HandleFrameworkMaintenance
{
    public function __construct(private readonly PreventRequestsDuringMaintenance $laravel) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1', 'api/v1/*')) {
            return $this->laravel->handle($request, $next);
        }

        $maintenance = app()->maintenanceMode();
        if ($maintenance->active()) {
            return MaintenanceResponse::make(retry: (int) ($maintenance->data()['retry'] ?? 60));
        }

        return $next($request);
    }
}

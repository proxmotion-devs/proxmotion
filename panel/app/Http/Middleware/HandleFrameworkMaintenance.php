<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\MaintenanceResponse;
use Closure;
use ErrorException;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use TypeError;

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
        if (! $maintenance->active()) {
            return $next($request);
        }

        try {
            $data = $maintenance->data();
        } catch (ErrorException|TypeError $error) {
            // The panel opened between the two reads (like Laravel's own middleware).
            if (app()->isDownForMaintenance()) {
                throw $error;
            }

            return $next($request);
        }

        return MaintenanceResponse::make(retry: self::seconds($data['retry'] ?? null));
    }

    /** `down --retry` takes seconds or a date, which Laravel keeps as an HTTP date. */
    private static function seconds(mixed $retry): int
    {
        if (is_numeric($retry)) {
            return (int) $retry;
        }

        $time = is_string($retry) ? strtotime($retry) : false;

        return $time === false ? 60 : $time - now()->getTimestamp();
    }
}

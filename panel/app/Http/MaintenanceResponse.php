<?php

declare(strict_types=1);

namespace App\Http;

use Illuminate\Http\JsonResponse;

final class MaintenanceResponse
{
    public static function make(?string $message = null, ?string $until = null, int $retry = 60): JsonResponse
    {
        return response()->json([
            'error' => 'maintenance',
            'message' => 'Maintenance is in progress. Please try again later.',
            'maintenance' => ['message' => $message, 'until' => $until],
        ], 503, [
            'Retry-After' => (string) max(1, min(3600, $retry)),
            'Cache-Control' => 'no-store',
        ]);
    }
}

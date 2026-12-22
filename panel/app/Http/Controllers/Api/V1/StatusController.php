<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Settings\CustomerMaintenance;
use Illuminate\Http\JsonResponse;

final class StatusController extends ApiController
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => ['maintenance' => CustomerMaintenance::status()]]);
    }
}

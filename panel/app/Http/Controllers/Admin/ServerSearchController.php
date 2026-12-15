<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Servers\ServerSearch;
use App\Http\Requests\Admin\ServerSearchRequest;
use Illuminate\Http\JsonResponse;

final class ServerSearchController
{
    public function __invoke(ServerSearchRequest $request, ServerSearch $search): JsonResponse
    {
        return response()->json(['data' => $search->suggestions(trim($request->string('search')->toString()))])
            ->header('Cache-Control', 'private, no-store');
    }
}

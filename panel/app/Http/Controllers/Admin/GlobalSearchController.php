<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Search\GlobalSearch;
use App\Http\Requests\Admin\ServerSearchRequest;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

final class GlobalSearchController
{
    public function __invoke(ServerSearchRequest $request, GlobalSearch $search, #[CurrentUser] User $admin): JsonResponse
    {
        return response()->json($search->find($admin, trim($request->string('search')->toString())))
            ->header('Cache-Control', 'private, no-store');
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Servers\BulkTermination;
use App\Http\Requests\Admin\BulkTerminateRequest;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

final class BulkTerminateController
{
    public function __invoke(BulkTerminateRequest $request, BulkTermination $termination, #[CurrentUser] User $admin): RedirectResponse
    {
        Inertia::flash('bulkTermination', $termination->queue($request->serverUuids(), $admin, $request->ip()));

        return back();
    }
}

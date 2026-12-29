<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Infrastructure\NetworkStorageOverview;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NetworkStorageIndexRequest;
use App\Models\AuditLog;
use App\Models\NetworkStorage;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class NetworkStorageController extends Controller
{
    public function index(NetworkStorageIndexRequest $request, #[CurrentUser] User $admin, NetworkStorageOverview $overview): Response
    {
        return Inertia::render('admin/network-storages/Index', $overview->page($request->filters(), $admin->hasPermission(Permission::ServersView), $admin->hasPermission(Permission::ExtensionsView)));
    }

    public function destroy(Request $request, NetworkStorage $networkStorage, #[CurrentUser] User $admin): RedirectResponse
    {
        DB::transaction(function () use ($request, $networkStorage, $admin): void {
            $missing = NetworkStorage::query()->inScope()->whereHas('cluster')->lockForUpdate()->findOrFail($networkStorage->id);
            abort_if($missing->is_present, 409, __('Proxmox still reports this storage.'));

            AuditLog::record('network_storage.forgotten', $admin, $missing->cluster, [
                'network_storage_id' => $missing->id, 'type' => $missing->type,
            ], $request->ip());
            $missing->delete();
        });

        $this->toast('success', 'Network storage forgotten.');

        return back();
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Infrastructure\SanOverview;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SanIndexRequest;
use App\Models\AuditLog;
use App\Models\SanLun;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SanController extends Controller
{
    /** The SAN LUNs and iSCSI sessions of the nodes (docs/adr/0105). */
    public function index(SanIndexRequest $request, SanOverview $overview): Response
    {
        return Inertia::render('admin/san/Index', $overview->page($request->filters()));
    }

    /** Forget a LUN one node no longer reports. Nothing changes on Proxmox. */
    public function destroy(Request $request, SanLun $lun, #[CurrentUser] User $admin): RedirectResponse
    {
        DB::transaction(function () use ($request, $lun, $admin): void {
            $missing = SanLun::query()->inScope()->lockForUpdate()->findOrFail($lun->id);
            abort_if($missing->is_present || $missing->expected_by !== null, 409, __('Proxmox still reports this LUN.'));

            AuditLog::record('san_lun.forgotten', $admin, $missing->node, ['wwid' => $missing->wwid], $request->ip());
            $missing->delete();
        });

        $this->toast('success', 'LUN forgotten.');

        return back();
    }
}

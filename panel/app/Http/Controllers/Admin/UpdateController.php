<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Installation\PanelUpdates;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class UpdateController extends Controller
{
    public function index(PanelUpdates $updates): Response
    {
        return Inertia::render('admin/Updates', $updates->page());
    }

    public function check(Request $request, #[CurrentUser] User $user, PanelUpdates $updates): RedirectResponse
    {
        $ok = $updates->check();
        AuditLog::record('panel.updates_checked', $user, null, ['success' => $ok], $request->ip());
        if ($ok) {
            $this->toast('success', 'Update check complete.');
        } else {
            $this->toast('error', 'Update check failed or already running. Try again later.');
        }

        return to_route('admin.updates.index');
    }
}

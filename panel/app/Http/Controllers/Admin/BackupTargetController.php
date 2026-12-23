<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Google\GoogleDrive;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BackupStorageRequest;
use App\Models\AuditLog;
use App\Models\BackupTarget;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class BackupTargetController extends Controller
{
    public function index(#[CurrentUser] User $user): Response
    {
        return Inertia::render('admin/backup-targets/Index', [
            'targets' => BackupTarget::query()->orderBy('name')->get(['uuid', 'name', 'type', 'customers', 'is_active', 'retention_days']),
            'google' => GoogleDrive::connected() !== null,
            'manage' => $user->hasPermission(Permission::BackupTargetsManage),
        ]);
    }

    public function store(BackupStorageRequest $request): RedirectResponse
    {
        $target = BackupTarget::query()->forceCreate($request->safe()->only(['type', 'name', 'customers', 'is_active', 'retention_days']) + ['config' => $request->connection()]);
        AuditLog::record('backup_target.created', $request->user(), $target, ['target' => $target->uuid], $request->ip());
        $this->toast('success', 'Backup target saved.');

        return back();
    }

    public function update(BackupStorageRequest $request, BackupTarget $target): RedirectResponse
    {
        // A new destination gets a new UUID. Retention must never delete from a replacement account.
        $target->forceFill($request->safe()->only(['name', 'customers', 'is_active', 'retention_days']))->save();
        AuditLog::record('backup_target.updated', $request->user(), $target, ['target' => $target->uuid], $request->ip());
        $this->toast('success', 'Backup target saved.');

        return back();
    }
}

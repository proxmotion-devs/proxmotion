<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Infrastructure\StorageCenter;
use App\Domain\Infrastructure\StorageHealthCollector;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StorageCenterRequest;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StorageController extends Controller
{
    /** Every storage and what is wrong below it (docs/adr/0108). */
    public function index(StorageCenterRequest $request, StorageCenter $center, #[CurrentUser] User $admin): Response
    {
        $node = $request->filled('node') ? Node::query()->inScope()->where('uuid', (string) $request->string('node'))->firstOrFail() : null;
        $cluster = $node === null && $request->filled('cluster')
            ? Cluster::query()->inScope()->where('uuid', (string) $request->string('cluster'))->firstOrFail() : null;

        return Inertia::render('admin/storage/Index', $center->page($cluster, $node, $admin->hasPermission(Permission::ServersView)));
    }

    /**
     * Choose whether new servers may put their disks on this storage, and
     * whether backups of servers may go to it (docs/adr/0051 §4).
     */
    public function update(Request $request, Storage $storage, StorageHealthCollector $health): RedirectResponse
    {
        $validated = $request->validate([
            'use_for_servers' => ['sometimes', 'required', 'boolean'],
            'use_for_backups' => ['sometimes', 'required', 'boolean'],
        ]);

        if (($validated['use_for_servers'] ?? false) && ! $storage->supportsVmDisks()) {
            throw ValidationException::withMessages([
                'use_for_servers' => __('This storage does not accept VM disks (content type "images").'),
            ]);
        }

        if (($validated['use_for_backups'] ?? false) && ! $storage->supportsBackups()) {
            throw ValidationException::withMessages([
                'use_for_backups' => __('This storage does not accept backups (content type "backup").'),
            ]);
        }

        // Unticking stays possible, so an unavailable storage can be taken out of use.
        foreach (['use_for_servers', 'use_for_backups'] as $key) {
            if (($validated[$key] ?? false) && ! $storage->{$key} && ! $storage->is_available) {
                throw ValidationException::withMessages([
                    $key => __('Proxmox reports this storage as not available.'),
                ]);
            }
        }

        $storage->update($validated);
        $health->rejudge($storage);
        AuditLog::record('storage.updated', $request->user(), $storage, ['storage' => $storage->name, ...$validated], $request->ip());

        $this->toast('success', match (true) {
            isset($validated['use_for_servers']) => $validated['use_for_servers'] ? 'New servers may now use :name.' : 'New servers no longer use :name.',
            isset($validated['use_for_backups']) => $validated['use_for_backups'] ? 'Backups may now go to :name.' : 'Backups no longer go to :name.',
            default => 'Storage :name updated.',
        }, ['name' => $storage->name]);

        return back();
    }
}

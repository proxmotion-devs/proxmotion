<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Infrastructure\StorageHealthCollector;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Storage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class StorageController extends Controller
{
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

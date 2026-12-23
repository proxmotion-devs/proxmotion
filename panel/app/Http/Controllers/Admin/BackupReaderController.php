<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Backups\BackupReader;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BackupStorageRequest;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Storage;
use Illuminate\Http\RedirectResponse;
use Throwable;

final class BackupReaderController extends Controller
{
    public function update(BackupStorageRequest $request, Storage $storage): RedirectResponse
    {
        abort_unless($storage->supportsBackups(), 422);
        $storage->forceFill(['reader' => $request->validated('type'), 'reader_config' => $request->connection() ?: null])->save();
        AuditLog::record('storage.reader_changed', $request->user(), $storage, ['storage' => $storage->id], $request->ip());
        $this->toast('success', 'Backup reader saved.');

        return back();
    }

    public function test(Storage $storage): RedirectResponse
    {
        $backup = Backup::query()->inScope()->where('node_id', $storage->node_id)->where('storage', $storage->name)->latest('id')->first();
        try {
            if ($backup !== null && $storage->type === 'pbs') {
                BackupReader::backupServer($backup)->check();
            } else {
                BackupReader::open($backup ?? throw new \RuntimeException)->read(0, 1);
            }
            $this->toast('success', 'The latest backup is readable.');
        } catch (Throwable) {
            $this->toast('error', 'No readable backup was found. Check the reader and try again.');
        }

        return back();
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Backups\BackupJobOverview;
use App\Domain\Backups\BackupOverview;
use App\Domain\Infrastructure\StorageCapabilities;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BackupIndexRequest;
use App\Http\Requests\Admin\BackupJobIndexRequest;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;

class BackupController extends Controller
{
    /** The backups of all servers (docs/adr/0107). They are taken and restored on the server's page. */
    public function index(BackupIndexRequest $request, BackupOverview $overview): Response
    {
        return Inertia::render('admin/server-backups/Index', $overview->page($request->filters()));
    }

    /** Every kind of backup job and how its last run went (docs/adr/0111). */
    public function jobs(BackupJobIndexRequest $request, BackupJobOverview $overview): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('admin/backup-jobs/Index', $overview->page($request->filters(), $user));
    }

    /** What each storage can be used for. */
    public function capabilities(): Response
    {
        return Inertia::render('admin/storage-capabilities/Index', ['storages' => StorageCapabilities::page()]);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Backups\BackupTransfers;
use App\Domain\Backups\TransferUnavailable;
use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Models\Server;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class BackupTransferController extends Controller
{
    public function store(Request $request, Server $server, Backup $backup, #[CurrentUser] User $admin): Response
    {
        abort_unless($backup->server_id === $server->id, 404);
        try {
            if ($request->routeIs('admin.servers.backups.download')) {
                $data = $request->validate(['export' => ['sometimes', 'required', 'uuid']]);
                $grant = BackupTransfers::issue($backup, $data['export'] ?? null, $admin);

                $response = Inertia::location($grant['url']);
                $response->headers->set('Cache-Control', 'no-store');

                return $response;
            }
            $request->validate(['target' => ['required', 'uuid']]);
            BackupTransfers::copy($backup, $request->string('target')->value(), $admin);
            $this->toast('success', 'Backup export queued.');
        } catch (TransferUnavailable) {
            $this->toast('error', 'The backup transfer is unavailable. Try again later.');
        }

        return back();
    }
}

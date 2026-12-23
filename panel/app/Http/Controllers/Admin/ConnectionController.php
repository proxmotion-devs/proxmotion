<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\PanelBackups\PanelBackupStore;
use App\Domain\Settings\Connections;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConnectionRequest;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The mail server and the remote targets of panel backups (docs/adr/0081).
 * Owners only, after confirming their password; secrets are never shown.
 */
class ConnectionController extends Controller
{
    public function edit(string $connection, #[CurrentUser] User $user): Response
    {
        abort_unless($user->isOwner(), 403);

        return Inertia::render('admin/settings/Connection', [
            'connection' => $connection,
            'values' => Connections::shown($connection),
            'secrets' => Connections::storedSecrets($connection),
            'source' => Connections::source($connection),
        ]);
    }

    public function update(ConnectionRequest $request, string $connection): RedirectResponse
    {
        $before = Connections::saved($connection) ?? [];
        $values = $request->values();
        Connections::save($connection, $values);
        $this->audit($request, $connection, 'settings.connection_saved', $before, $values);
        $this->toast('success', 'Connection saved.');

        return back();
    }

    public function destroy(Request $request, string $connection, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($user->isOwner(), 403);

        if (Connections::source($connection) !== 'env') {
            $before = Connections::saved($connection) ?? [];
            Connections::forget($connection);
            $this->audit($request, $connection, 'settings.connection_removed', $before, []);
        }

        $this->toast('success', 'The values of .env are used again.');

        return back();
    }

    /** Write, read back and delete a small file on a backup target. */
    public function test(string $connection, #[CurrentUser] User $user, PanelBackupStore $store): RedirectResponse
    {
        abort_unless($user->isOwner(), 403);
        abort_unless(in_array($connection, PanelBackupStore::TARGETS, true), 404);
        $failure = $store->test($connection);

        if ($failure === null) {
            $this->toast('success', 'The target works: a test file was written, read back and deleted.');
        } else {
            $this->toast('error', $failure['key'], array_map(strval(...), $failure['replace']));
        }

        return back();
    }

    /**
     * What changed, never a secret.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, string $connection, string $action, array $before, array $after): void
    {
        $changes = [];

        foreach (Connections::FIELDS[$connection] as $field) {
            [$from, $to] = [$before[$field] ?? null, $after[$field] ?? null];

            if ($from !== $to) {
                $changes[$field] = in_array($field, Connections::SECRETS[$connection], true) ? 'changed' : ['from' => $from, 'to' => $to];
            }
        }

        AuditLog::record($action, $request->user(), null, ['connection' => $connection, 'changes' => $changes], $request->ip());
    }
}

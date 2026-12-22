<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\PanelBackups\BackupEmail;
use App\Domain\PanelBackups\BackupKeys;
use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\PanelBackups\PanelBackups;
use App\Domain\PanelBackups\PanelBackupStore;
use App\Domain\Settings\Branding;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Jobs\PanelBackups\PendingWork;
use App\Jobs\PanelBackups\RestorePanelBackup;
use App\Jobs\PanelBackups\RunPanelBackup;
use App\Jobs\PanelBackups\TestPanelBackupRestore;
use App\Jobs\PanelBackups\VerifyPanelBackup;
use App\Models\AuditLog;
use App\Models\PanelBackup;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The Panel backups page (docs/adr/0068 §6). Every long operation runs in
 * the queue; the page polls while one runs.
 */
final class PanelBackupController extends Controller
{
    /** How long a download link stays valid. */
    private const int DOWNLOAD_MINUTES = 5;

    public function index(#[CurrentUser] User $user, PanelBackups $backups, PanelBackupStore $store): Response
    {
        $rows = PanelBackup::query()->latest('id')->paginate(20)->withQueryString();
        $succeeded = PanelBackup::query()->succeeded();
        $pending = PendingWork::state();

        return Inertia::render('admin/panel-backups/Index', [
            'backups' => $rows->through(fn (PanelBackup $backup) => $this->row($backup)),
            'status' => [
                'last_attempt' => $this->moment(PanelBackup::query()->latest('id')->first(), 'created_at'),
                'last_success' => $this->moment((clone $succeeded)->latest('id')->first(), 'finished_at'),
                'last_verified' => $this->moment(PanelBackup::query()->whereNotNull('verified_at')->latest('verified_at')->first(), 'verified_at', 'verify_ok'),
                'last_restore_test' => $this->moment(PanelBackup::query()->whereNotNull('restore_tested_at')->latest('restore_tested_at')->first(), 'restore_tested_at', 'restore_test_ok'),
                'next_scheduled' => $backups->next()?->toIso8601String(),
                'schedule' => PanelSettings::get('panel_backup_schedule'),
                'key' => BackupKeys::configured(),
                'email_enabled' => BackupEmail::recipient() !== null,
                'email_mailer' => BackupEmail::mailerReady(),
                'targets' => $store->chosen(),
                'pending' => $pending,
                'busy' => $pending !== null || PanelBackup::query()->where('status', 'running')->exists() || (Cache::get(RestorePanelBackup::STATE)['status'] ?? null) === 'running',
                'restore' => Cache::get(RestorePanelBackup::STATE),
            ],
            'can' => [
                'manage' => $user->hasPermission(Permission::PanelBackupsManage),
                'restore' => $user->hasPermission(Permission::PanelBackupsRestore),
                'settings' => $user->hasPermission(Permission::SettingsView),
            ],
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        if (! BackupKeys::configured()) {
            return $this->refuse('No backup key is set: add PROXMOTION_BACKUP_KEY to .env (see the panel backups guide).');
        }

        (new RunPanelBackup($user->id))->start();
        AuditLog::record('panel.backup_requested', $user, null, [], $request->ip());
        $this->toast('success', 'The backup was started. It is listed here once it has finished.');

        return to_route('admin.panel-backups.index');
    }

    public function verify(Request $request, #[CurrentUser] User $user, PanelBackup $panelBackup): RedirectResponse
    {
        if (! $this->usable($panelBackup)) {
            return $this->refuse('This backup has no archive.');
        }

        (new VerifyPanelBackup($panelBackup->id))->start();
        AuditLog::record('panel.backup_verify_requested', $user, $panelBackup, [], $request->ip());
        $this->toast('success', 'The check was started.');

        return back();
    }

    public function email(Request $request, #[CurrentUser] User $user, PanelBackup $panelBackup, BackupEmail $email): RedirectResponse
    {
        if (! $email->queue($panelBackup, again: true)) {
            return $this->refuse('This backup cannot be emailed. Check its verification and the backup email settings.');
        }

        AuditLog::record('panel.backup_email_requested', $user, $panelBackup, [], $request->ip());
        $this->toast('success', 'Backup email queued.');

        return back();
    }

    public function test(Request $request, #[CurrentUser] User $user, PanelBackup $panelBackup): RedirectResponse
    {
        if (! $this->usable($panelBackup)) {
            return $this->refuse('This backup has no archive.');
        }

        (new TestPanelBackupRestore($panelBackup->id))->start();
        AuditLog::record('panel.backup_test_requested', $user, $panelBackup, [], $request->ip());
        $this->toast('success', 'The restore test was started. It never changes the panel.');

        return back();
    }

    /**
     * A link to the archive, valid for a few minutes and only for this
     * administrator's session (docs/adr/0068 §6).
     */
    public function download(Request $request, #[CurrentUser] User $user, PanelBackup $panelBackup): RedirectResponse
    {
        if (! $this->usable($panelBackup) || ! $panelBackup->hasFile()) {
            $this->toast('error', 'The archive file :file does not exist.', ['file' => (string) $panelBackup->file]);

            return to_route('admin.panel-backups.index');
        }

        $link = URL::temporarySignedRoute('admin.panel-backups.file', now()->addMinutes(self::DOWNLOAD_MINUTES), [
            'panelBackup' => $panelBackup, 'user' => $user->id,
        ]);

        // After the password or passkey page the browser comes here as a page visit, which would
        // show the archive as text: open the list, which starts the download.
        if ($request->hasHeader('X-Inertia')) {
            Inertia::flash('download', $link);

            return to_route('admin.panel-backups.index');
        }

        return redirect()->away($link);
    }

    public function file(Request $request, #[CurrentUser] User $user, PanelBackup $panelBackup): BinaryFileResponse
    {
        abort_unless((int) $request->query('user') === $user->id && $panelBackup->hasFile(), 403);

        AuditLog::record('panel.backup_downloaded', $user, $panelBackup, ['file' => $panelBackup->file], $request->ip());

        return response()->download((string) $panelBackup->path(), (string) $panelBackup->file, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * What a restore would bring back, after the password was confirmed.
     */
    public function preview(PanelBackups $backups, PanelBackup $panelBackup): Response|RedirectResponse
    {
        if (! $this->usable($panelBackup)) {
            return $this->refuse('This backup has no archive.');
        }

        try {
            $preview = $backups->inspect($backups->localPath($panelBackup));
            $error = null;
        } catch (PanelBackupFailed $failed) {
            $preview = null;
            $error = $failed->toError();
        }

        return Inertia::render('admin/panel-backups/Restore', [
            'backup' => $this->row($panelBackup),
            'preview' => $preview === null ? null : [
                ...$preview,
                'tables' => collect($preview['tables'])->map(fn (int $rows, string $table) => ['table' => $table, 'rows' => $rows])->values()->all(),
                'missing_migrations' => count($preview['missing_migrations']),
                'extra_migrations' => count($preview['extra_migrations']),
            ],
            'error' => $error,
            'confirmation' => Branding::name(),
        ]);
    }

    public function restore(Request $request, #[CurrentUser] User $user, PanelBackups $backups, PanelBackup $panelBackup): RedirectResponse
    {
        $request->validate(['confirm' => ['required', 'string', 'in:'.Branding::name()]], [
            'confirm.in' => __('Type the panel\'s name exactly as shown.'),
        ]);

        if (! $this->usable($panelBackup)) {
            return $this->refuse('This backup has no archive.');
        }

        try {
            $preview = $backups->inspect($backups->localPath($panelBackup));
        } catch (PanelBackupFailed $failed) {
            return $this->refuse($failed->key, $failed->replace);
        }

        if (! $preview['compatible']) {
            return $this->refuse('This backup comes from another database schema (:version). Install Proxmotion :version and restore it there from the command line.', ['version' => $preview['schema_version']]);
        }

        if (! $preview['app_key_matches']) {
            return $this->refuse('This backup was taken with another APP_KEY: encrypted values in it could not be read. Restore it with the APP_KEY it was taken with.');
        }

        RestorePanelBackup::record('running', ['backup' => $panelBackup->uuid, 'file' => $panelBackup->file, 'by' => $user->name, 'step' => 'Waiting for a queue worker']);
        RestorePanelBackup::dispatch($panelBackup->id, $user->id);
        AuditLog::record('panel.backup_restore_requested', $user, $panelBackup, ['file' => $panelBackup->file], $request->ip());
        $this->toast('success', 'The restore was started. The panel is unavailable for a few minutes while it runs.');

        return to_route('admin.panel-backups.index');
    }

    public function destroy(Request $request, #[CurrentUser] User $user, PanelBackups $backups, PanelBackup $panelBackup): RedirectResponse
    {
        if ($panelBackup->status === 'running') {
            return $this->refuse('A running backup cannot be deleted.');
        }

        $backups->delete($panelBackup);
        AuditLog::record('panel.backup_deleted', $user, null, ['uuid' => $panelBackup->uuid, 'file' => $panelBackup->file], $request->ip());
        $this->toast('success', 'Backup deleted.');

        return to_route('admin.panel-backups.index');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(PanelBackup $backup): array
    {
        $lost = $backup->email_status === 'queued' && ! BackupEmail::waiting($backup);

        return [
            'uuid' => $backup->uuid,
            'kind' => $backup->kind,
            'status' => $backup->status,
            'file' => $backup->file,
            'size' => $backup->size_bytes,
            'panel_version' => $backup->panel_version,
            'rows' => $backup->summary['rows'] ?? null,
            'tables' => isset($backup->summary['tables']) ? count($backup->summary['tables']) : null,
            'files' => $backup->summary['files'] ?? null,
            'copies' => collect($backup->copies ?? [])->map(fn (array $copy, string $target) => ['target' => $target, 'status' => $copy['status'], 'error' => $copy['error'] ?? null])->values()->all(),
            'error' => $backup->error,
            'by' => $backup->user_name,
            'created_at' => $backup->created_at?->toIso8601String(),
            'finished_at' => $backup->finished_at?->toIso8601String(),
            'local' => $backup->hasFile(),
            'email_status' => $lost ? 'failed' : $backup->email_status,
            'email_error' => $lost ? 'The email was lost in the queue. Send it again.' : $backup->email_error,
            'email_sent_at' => $backup->email_sent_at?->toIso8601String(),
            'can_email' => BackupEmail::canSend($backup),
            'verified_at' => $backup->verified_at?->toIso8601String(),
            'verify_ok' => $backup->verify_ok,
            'verify_error' => $backup->verify_error,
            'restore_tested_at' => $backup->restore_tested_at?->toIso8601String(),
            'restore_test_ok' => $backup->restore_test_ok,
            'restore_test_error' => $backup->restore_test_error,
            'restored_at' => $backup->restored_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{uuid: string, at: string|null, ok: bool|null}|null
     */
    private function moment(?PanelBackup $backup, string $column, ?string $ok = null): ?array
    {
        if ($backup === null) {
            return null;
        }

        $at = $backup->getAttribute($column);

        return [
            'uuid' => $backup->uuid,
            'at' => $at?->toIso8601String(),
            // Null while it runs: neither succeeded nor failed.
            'ok' => match (true) {
                $ok !== null => $backup->getAttribute($ok),
                $backup->status === 'running' => null,
                default => $backup->status === 'succeeded',
            },
        ];
    }

    private function usable(PanelBackup $backup): bool
    {
        return $backup->status === 'succeeded' && $backup->file !== null;
    }

    /**
     * @param  array<string, string|int>  $replace
     */
    private function refuse(string $message, array $replace = []): RedirectResponse
    {
        $this->toast('error', $message, array_map(strval(...), $replace));

        return back();
    }
}

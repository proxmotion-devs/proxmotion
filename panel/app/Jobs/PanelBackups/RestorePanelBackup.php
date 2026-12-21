<?php

declare(strict_types=1);

namespace App\Jobs\PanelBackups;

use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\PanelBackups\PanelBackups;
use App\Models\AuditLog;
use App\Models\PanelBackup;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * A restore an administrator confirmed on the Panel backups page
 * (docs/adr/0068 §6, §7). Its progress and outcome are kept in the cache,
 * which is not part of the database the restore replaces, so the page can
 * show them afterwards.
 */
class RestorePanelBackup implements ShouldQueue
{
    use Queueable;

    /** Where the page reads the latest restore from. */
    public const string STATE = 'panel-backups:restore';

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $backupId, public ?int $userId = null) {}

    /**
     * @param  array<string, mixed>  $values
     */
    public static function record(string $status, array $values = []): void
    {
        Cache::put(self::STATE, ['status' => $status, 'at' => now()->toIso8601String(), ...$values], now()->addDay());
    }

    public function handle(PanelBackups $backups): void
    {
        $backup = PanelBackup::query()->find($this->backupId);
        $user = User::query()->find($this->userId);

        if ($backup === null) {
            self::record('failed', ['error' => ['key' => 'No backup has this uuid.', 'replace' => []]]);

            return;
        }

        $context = ['backup' => $backup->uuid, 'file' => $backup->file, 'by' => $user?->name];
        self::record('running', [...$context, 'step' => 'Checking the backup']);

        try {
            $backups->restore($backups->localPath($backup), $user, progress: fn (string $step) => self::record('running', [...$context, 'step' => $step]));
            self::record('succeeded', $context);
        } catch (Throwable $error) {
            $message = $error instanceof PanelBackupFailed
                ? $error->toError()
                : ['key' => 'The backup failed: :error', 'replace' => ['error' => Str::limit($error->getMessage(), 300)]];

            if (! $error instanceof PanelBackupFailed) {
                report($error);
            }

            self::record('failed', [...$context, 'error' => $message]);
            AuditLog::record('panel.backup_restore_failed', User::query()->find($this->userId), null, [...$context, 'error' => $message['key']]);
        }
    }
}

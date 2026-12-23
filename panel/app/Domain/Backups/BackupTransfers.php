<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Domain\Settings\PanelSettings;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Jobs\CopyBackup;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupExport;
use App\Models\BackupTarget;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

final class BackupTransfers
{
    /** Same first lock as TaskRunner. No transfer can start behind a queued removal. */
    public static function lock(Server $server, int $id, User|ApiToken $actor): Backup
    {
        $current = Server::query()->lockForUpdate()->findOrFail($server->id);
        abort_if($actor instanceof ApiToken && $actor->billing_system_id !== $current->billing_system_id, 404);
        $backup = $current->backups()->lockForUpdate()->findOrFail($id);
        $backup->setRelation('server', $current);
        if ($current->status !== ServerStatus::Active || $current->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->exists()) {
            throw new TransferUnavailable;
        }

        return $backup;
    }

    public static function copy(Backup $source, string $uuid, ApiToken|User $actor): BackupExport
    {
        return DB::transaction(function () use ($source, $uuid, $actor) {
            $backup = self::lock($source->server, $source->id, $actor);
            $target = BackupTarget::available($actor instanceof ApiToken ? $backup->server : null)->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            if (! BackupReader::exportable($backup)) {
                throw new TransferUnavailable;
            }
            if ($backup->exports()->where('backup_target_id', $target->id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw new TransferUnavailable('backup_export_not_ready', 409);
            }
            $export = $backup->exports()->forceCreate([
                'server_id' => $backup->server_id, 'backup_target_id' => $target->id, 'status' => 'queued',
                'user_id' => $actor instanceof User ? $actor->id : null, 'api_token_id' => $actor instanceof ApiToken ? $actor->id : null,
                'size_bytes' => $backup->size_bytes, 'bytes_done' => 0,
            ]);
            AuditLog::record('backup.export_requested', $actor, $backup->server, ['backup' => $backup->uuid, 'export' => $export->uuid, 'target' => $target->uuid]);
            CopyBackup::dispatch($export->id)->afterCommit();

            return $export->setRelation('target', $target);
        });
    }

    public static function ready(Backup $backup, ?string $uuid, ApiToken|User $actor): ?BackupExport
    {
        if ($uuid === null) {
            if (! BackupReader::available($backup)) {
                throw new TransferUnavailable;
            }

            return null;
        }
        $export = $backup->exports()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
        BackupTarget::available($actor instanceof ApiToken ? $backup->server : null)->whereKey($export->backup_target_id)->firstOrFail();
        if (in_array($export->status, ['queued', 'running'], true)) {
            throw new TransferUnavailable('backup_export_not_ready', 409);
        }
        if ($export->status !== 'completed' || ($export->expires_at !== null && ! $export->expires_at->isFuture())) {
            throw new TransferUnavailable;
        }

        return $export;
    }

    /** @return array{url:string,expires_at:string} */
    public static function issue(Backup $source, ?string $uuid, ApiToken|User $actor): array
    {
        $key = 'backup-download:'.$source->server_id;
        if (RateLimiter::hit($key, 60) > 5) {
            throw new TransferUnavailable('too_many_requests', 429);
        }

        return DB::transaction(function () use ($source, $uuid, $actor) {
            $backup = self::lock($source->server, $source->id, $actor);
            $export = self::ready($backup, $uuid, $actor);
            $expires = now()->addSeconds(60);
            $nonce = Str::random(48);
            DB::table('backup_downloads')->insert([
                'digest' => hash('sha256', $nonce), 'backup_id' => $backup->id, 'server_id' => $backup->server_id,
                'billing_system_id' => $backup->server->billing_system_id, 'backup_export_id' => $export?->id,
                'api_token_id' => $actor instanceof ApiToken ? $actor->id : null, 'user_id' => $actor instanceof User ? $actor->id : null, 'expires_at' => $expires,
            ]);
            AuditLog::record('backup.download_issued', $actor, $backup->server, ['backup' => $backup->uuid, 'export' => $uuid]);

            // Signed without the host: the link leads to the download address, if there is one (ADR 0086).
            $path = URL::temporarySignedRoute('backup.download', $expires, ['server' => $backup->server->uuid, 'backup' => $backup->uuid, 'nonce' => $nonce], absolute: false);

            return ['url' => rtrim((string) (PanelSettings::get('download_url') ?? url('/')), '/').$path, 'expires_at' => $expires->toIso8601String()];
        });
    }
}

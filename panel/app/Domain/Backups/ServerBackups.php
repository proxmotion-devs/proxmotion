<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Domain\Apps\AppInstallations;
use App\Enums\BackupKind;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Server;
use App\Models\Storage;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\TaskRunner;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Backups of a server's VM (docs/adr/0051 §4): full copies made by vzdump
 * on a storage administrators ticked *Use for backups*, at most the server's
 * backup_slots. Taking, restoring and deleting one are tasks
 * (CreateBackupPipeline, RestoreBackupPipeline, DeleteBackupPipeline); the
 * row is written once Proxmox has the backup and removed once it no longer
 * has it. Backups survive reinstalls and belong to their server only.
 */
final readonly class ServerBackups
{
    /** At most this many characters of a label. */
    public const int LABEL_LENGTH = 64;

    public function __construct(private TaskRunner $tasks) {}

    /**
     * Where the server's next backup goes: of the storages marked for
     * backups that its node reaches, the available one with the most free
     * room. Shared storages appear once per node, so the node's own rows
     * are those it reaches.
     */
    public static function storageFor(Server $server): ?Storage
    {
        $storages = $server->node->relationLoaded('storages')
            ? $server->node->storages->filter(fn (Storage $storage) => $storage->use_for_backups && $storage->is_available)
            : $server->node->storages()->where('use_for_backups', true)->where('is_available', true)->get();

        return $storages
            ->filter(fn (Storage $storage) => $storage->supportsBackups())
            ->sortByDesc(fn (Storage $storage) => $storage->freeBytes() ?? -1)
            ->first();
    }

    /**
     * Why the server cannot take backups at all (translatedMessage() for
     * pages), or null. $storage: what storageFor() found, when the caller
     * already looked it up (false: look it up here).
     */
    public static function unavailable(Server $server, Storage|false|null $storage = false): ?BackupsUnavailable
    {
        if ($server->backup_slots === 0) {
            return BackupsUnavailable::notInPlan();
        }

        return ($storage === false ? self::storageFor($server) : $storage) === null ? BackupsUnavailable::noStorage() : null;
    }

    /**
     * Why the backup cannot be restored onto its server where it is now
     * (translatedMessage() for pages), or null: its node must reach the
     * backup's storage, which a move to another node or cluster, or a storage
     * that is away, may have changed. $storages: the node's storages by name, when already loaded.
     *
     * @param  Collection<string, Storage>|null  $storages
     */
    public static function notRestorable(Backup $backup, Server $server, ?Collection $storages = null): ?BackupNotRestorable
    {
        if ($backup->cluster_id !== $server->cluster_id) {
            return new BackupNotRestorable('This backup is on another cluster than the server.');
        }

        if ($backup->missing_since !== null) {
            return new BackupNotRestorable('Proxmox no longer lists this backup on its storage.');
        }

        $storage = $storages !== null
            ? $storages->get($backup->storage)
            : $server->node->storages()->where('name', $backup->storage)->first();
        $reachable = $storage !== null && $storage->is_available && ($storage->is_shared || $backup->node_id === $server->node_id);

        return $reachable ? null : new BackupNotRestorable('The server\'s node cannot reach the storage of this backup.');
    }

    /**
     * The server's backups, oldest first. The storage only for
     * administrators: billing systems have no use for it nor the volume.
     *
     * @return list<array{id: string, kind: string, label: string|null, size_bytes: int|null, os_template: string|null, created_at: string|null, restorable: bool, unrestorable_reason: string|null, downloadable: bool, exportable: bool, download_unavailable_reason:string|null, storage?: string, checked_at?: string|null, missing_since?: string|null, verified?: bool|null, encrypted?: bool, protected?: bool, exports?:array<int,array<string,mixed>>}>
     */
    public static function describe(Server $server, bool $withStorage = false): array
    {
        $storages = $server->node->storages()->get()->keyBy('name');

        return array_values($server->backups()->with(['osTemplate', 'node.storages', ...($withStorage ? ['exports.target'] : [])])->orderBy('id')->get()->map(function (Backup $backup) use ($server, $withStorage, $storages) {
            $active = $server->status === ServerStatus::Active;
            $available = $active && BackupReader::available($backup);
            $reason = self::notRestorable($backup, $server, $storages);

            return [
                ...($withStorage ? ['storage' => $backup->storage, ...$backup->condition(), 'exports' => $backup->exports->map->describe()->all()] : []),
                'downloadable' => $available,
                'exportable' => $active && BackupReader::exportable($backup),
                'download_unavailable_reason' => $available ? null : 'backup_export_unavailable',
                'id' => $backup->uuid,
                'kind' => $backup->kind->value,
                'label' => $backup->label,
                'size_bytes' => $backup->size_bytes,
                'os_template' => $backup->osTemplate?->name,
                'created_at' => $backup->created_at?->toIso8601String(),
                'restorable' => $reason === null,
                'unrestorable_reason' => $reason?->translatedMessage(),
            ];
        })->all());
    }

    /**
     * The recovery point to name before asking for confirmation (ADR 0074 §1).
     * A running operation, including a restore or deletion, reserves the server.
     *
     * @return array{id: string, label: string|null, created_at: string|null}|null
     */
    public static function replaces(Server $server): ?array
    {
        if ($server->status !== ServerStatus::Active || $server->backup_slots === 0
            || $server->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->exists()) {
            return null;
        }

        try {
            $backup = self::replacement($server);
        } catch (BackupPinned|BackupSlotsFull) {
            return null;
        }

        return $backup === null ? null : [
            'id' => $backup->uuid,
            'label' => $backup->label,
            'created_at' => $backup->created_at?->toIso8601String(),
        ];
    }

    /** A free slot needs no deletion. A lowered quota never triggers bulk eviction. */
    private static function replacement(Server $server): ?Backup
    {
        $backups = $server->backups()->orderBy('created_at')->orderBy('id')
            ->limit($server->backup_slots + 1)->get(['id', 'uuid', 'label', 'kind', 'created_at']);

        if ($backups->count() < $server->backup_slots) {
            return null;
        }

        if ($backups->count() === $server->backup_slots && $backups->every(fn (Backup $backup) => $backup->kind === BackupKind::Scheduled)) {
            // One that is copied or downloaded right now stays.
            return $backups->first(fn (Backup $backup) => ! $backup->isPinned())
                ?? throw new BackupPinned('Every backup is being exported or downloaded. Try again once that has finished.');
        }

        throw new BackupSlotsFull('All backup slots are in use. Delete a backup first.');
    }

    /**
     * Reserve the slot and the exact scheduled backup in the same transaction
     * as the task. The admin must have confirmed that particular recovery point.
     *
     * @throws ProvisioningException
     */
    public function take(Server $server, ?string $label, User|ApiToken $actor, ?string $ipAddress, ?string $confirmedReplacement = null): Task
    {
        $label = $label === null || trim($label) === '' ? null : trim($label);

        return $this->admitted($server, fn (): Task => $this->tasks->start($server, TaskType::CreateBackup, $actor, allowedFrom: [ServerStatus::Active], input: function (Server $current) use ($label, $actor, $ipAddress, $confirmedReplacement): array {
            $storage = self::destination($current);
            $backup = self::replacement($current);
            BackupSchedules::ensureCapacity($current, $storage);

            if ($actor instanceof User && $backup?->uuid !== $confirmedReplacement) {
                throw new ProvisioningException('The backup list has changed. Review the oldest scheduled backup and confirm again.');
            }

            $eviction = $backup === null ? [] : ['replaces' => $backup->uuid, 'replaces_label' => $backup->label];
            AuditLog::record('server.backup_requested', $actor, $current, [
                'hostname' => $current->hostname, 'storage' => $storage->name, 'label' => $label, ...$eviction,
            ], $ipAddress);

            return [...self::input($storage, BackupKind::Manual, $label), ...$eviction];
        }));
    }

    /**
     * Scheduled backups may go over the slots by one before pruning. Claim
     * the window under the same lock, even if the task later fails.
     *
     * @throws ProvisioningException
     */
    public function takeScheduled(Server $server, Storage $storage, CarbonInterface $start, CarbonInterface $now): Task
    {
        if ((int) $server->getAttribute('manual_backups_count') >= $server->backup_slots) {
            throw BackupsUnavailable::manualSlotsFull();
        }

        return $this->admitted($server, fn (): Task => $this->tasks->start($server, TaskType::CreateBackup, allowedFrom: [ServerStatus::Active], input: function (Server $current) use ($storage, $start, $now): array {
            $destination = self::destination($current);
            if (! $storage->is($destination)) {
                throw BackupsUnavailable::noStorage();
            }

            if ($current->backups()->where('kind', BackupKind::Manual)->count() >= $current->backup_slots) {
                throw BackupsUnavailable::manualSlotsFull();
            }

            BackupSchedules::ensureCapacity($current, $destination);
            BackupSchedules::claimWindow($current, $start, $now);

            return self::input($destination, BackupKind::Scheduled, null);
        }));
    }

    /**
     * One admission per cluster at a time. The lock comes before anything is read: MariaDB
     * and MySQL answer the plain reads of a transaction from the moment of its first one, so
     * a backup admitted while this one waited would not be counted against the limits.
     *
     * @param  Closure(): Task  $start
     */
    private function admitted(Server $server, Closure $start): Task
    {
        return DB::transaction(function () use ($server, $start): Task {
            $server->cluster()->lockForUpdate()->firstOrFail();

            return $start();
        }, attempts: 3);
    }

    private static function destination(Server $server): Storage
    {
        if ($server->backup_slots === 0) {
            throw BackupsUnavailable::notInPlan();
        }

        // Held already by admitted(), unless the server changed its cluster meanwhile.
        $server->cluster()->lockForUpdate()->firstOrFail();

        return self::storageFor($server) ?? throw BackupsUnavailable::noStorage();
    }

    /** @return array<string, mixed> */
    private static function input(Storage $storage, BackupKind $kind, ?string $label): array
    {
        return [
            'backup' => (string) Str::uuid(),
            'storage' => $storage->name,
            'storage_type' => $storage->type,
            'kind' => $kind->value,
            'label' => $label,
        ];
    }

    /**
     * Queue a restore: the VM is replaced by the backup, then the panel
     * writes its own state back (docs/adr/0051 §5). Not while an app script
     * runs: the restore would take its disk away under it, and it runs
     * outside the server's tasks.
     *
     * @throws ProvisioningException
     */
    public function restore(Server $server, Backup $backup, User|ApiToken $actor, ?string $ipAddress): Task
    {
        self::ensureActive($server);

        $notRestorable = self::notRestorable($backup, $server);

        if ($notRestorable !== null) {
            throw $notRestorable;
        }

        if (AppInstallations::scriptRunning($server)) {
            throw new ProvisioningException('An app script is running on this server: wait until it has finished, or cancel it.');
        }

        // Together: a request that failed after the task was queued would be sent again.
        return DB::transaction(function () use ($server, $backup, $actor, $ipAddress): Task {
            $task = $this->tasks->start($server, TaskType::RestoreBackup, $actor, input: ['backup' => $backup->uuid], allowedFrom: [ServerStatus::Active], guard: function (Server $current) use ($backup): void {
                self::noAppScript($current);
                self::ensureStillRestorable($current, $backup);
            });

            AuditLog::record('server.backup_restore_requested', $actor, $server, ['hostname' => $server->hostname, 'backup' => $backup->uuid, 'volume' => $backup->volume, 'label' => $backup->label], $ipAddress);

            return $task;
        }, attempts: 3);
    }

    /**
     * Queue deleting a backup; also while the server is suspended, to free
     * its storage, and once it is terminated, for backups kept after it
     * (docs/adr/0051 §6).
     *
     * @throws ProvisioningException
     */
    public function delete(Server $server, Backup $backup, User|ApiToken $actor, ?string $ipAddress): Task
    {
        if (! in_array($server->status, [ServerStatus::Active, ServerStatus::Suspended, ServerStatus::Terminated], true)) {
            throw ProvisioningException::notWhile($server);
        }

        // Together: a request that failed after the task was queued would be sent again.
        return DB::transaction(function () use ($server, $backup, $actor, $ipAddress): Task {
            $task = $this->tasks->start($server, TaskType::DeleteBackup, $actor, input: ['backup' => $backup->uuid], allowedFrom: [ServerStatus::Active, ServerStatus::Suspended, ServerStatus::Terminated], guard: fn () => self::ensureFree($backup));

            AuditLog::record('server.backup_deleted', $actor, $server, ['hostname' => $server->hostname, 'backup' => $backup->uuid, 'volume' => $backup->volume, 'label' => $backup->label], $ipAddress);

            return $task;
        }, attempts: 3);
    }

    /** A deletion or the retention may have finished since the backup was chosen: the server is not stopped for one that is gone. */
    private static function ensureStillRestorable(Server $current, Backup $backup): void
    {
        $fresh = $current->backups()->whereKey($backup->id)->first()
            ?? throw new ProvisioningException('The backup no longer exists.');
        $notRestorable = self::notRestorable($fresh, $current);

        if ($notRestorable !== null) {
            throw $notRestorable;
        }

        self::ensureFree($fresh);
    }

    /** Checked under the server lock shared with transfer creation. */
    private static function ensureFree(Backup $backup): void
    {
        if ($backup->isPinned()) {
            throw new BackupPinned('This backup is being exported or downloaded.');
        }
    }

    /** A restore would take the disk away from a running app script. */
    private static function noAppScript(Server $server): void
    {
        if (AppInstallations::scriptRunning($server)) {
            throw new ProvisioningException('An app script is running on this server: wait until it has finished, or cancel it.');
        }
    }

    /**
     * @throws ProvisioningException
     */
    private static function ensureActive(Server $server): void
    {
        if ($server->status !== ServerStatus::Active) {
            throw ProvisioningException::notWhile($server);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Domain\Apps\AppInstallations;
use App\Enums\ServerStatus;
use App\Enums\TaskType;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\Snapshot;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\TaskRunner;
use Illuminate\Support\Facades\DB;

/**
 * Snapshots of a server's VM (docs/adr/0051 §3): disk and configuration, no
 * RAM, at most the server's snapshot_slots. Taking, rolling back and
 * deleting one are tasks (SnapshotPipeline); the row is written once
 * Proxmox has the snapshot and removed once it no longer has it.
 */
final readonly class ServerSnapshots
{
    /** At most this many characters of a label. */
    public const int LABEL_LENGTH = 64;

    public function __construct(private TaskRunner $tasks) {}

    /**
     * Why the server cannot take snapshots at all (translatedMessage() for pages), or null.
     */
    public static function unavailable(Server $server): ?SnapshotsUnavailable
    {
        if ($server->snapshot_slots === 0) {
            return new SnapshotsUnavailable('Snapshots are not part of this server\'s plan.');
        }

        if ($server->storage?->takesSnapshots() === false) {
            return new SnapshotsUnavailable('The storage of this server (:type) does not support snapshots.', ['type' => $server->storage->type]);
        }

        return null;
    }

    /**
     * The server's snapshots, oldest first. For administrators also why one
     * cannot be rolled back to.
     *
     * @return list<array{id: string, label: string|null, created_at: string|null, rollback_blocked?: string|null}>
     */
    public static function describe(Server $server, bool $withBlocked = false): array
    {
        $snapshots = $server->snapshots()->orderBy('id')->get();

        return array_values($snapshots->map(fn (Snapshot $snapshot) => [
            'id' => $snapshot->uuid,
            'label' => $snapshot->label,
            'created_at' => $snapshot->created_at?->toIso8601String(),
            ...($withBlocked ? ['rollback_blocked' => self::rollbackBlocked($server, $snapshot, $snapshots->last())?->translatedMessage()] : []),
        ])->all());
    }

    /** Asking Proxmox for an older one would fail, and leave the server in an error it does not have. */
    private static function rollbackBlocked(Server $server, Snapshot $snapshot, ?Snapshot $newest): ?ProvisioningException
    {
        return $newest === null || $newest->is($snapshot) || $server->storage?->rollsBackOnlyToNewest() !== true ? null
            : new ProvisioningException('The storage of this server can only roll back to the newest snapshot. Delete the newer ones first.');
    }

    private static function assertRollback(Server $server, Snapshot $snapshot): void
    {
        $blocked = self::rollbackBlocked($server, $snapshot, $server->snapshots()->orderByDesc('id')->first());

        if ($blocked !== null) {
            throw $blocked;
        }
    }

    /**
     * Queue a new snapshot.
     *
     * @throws ProvisioningException
     */
    public function take(Server $server, ?string $label, User|ApiToken $actor, ?string $ipAddress): Task
    {
        self::ensureActive($server);

        $unavailable = self::unavailable($server);

        if ($unavailable !== null) {
            throw $unavailable;
        }

        $slotsLeft = function (Server $server): void {
            if ($server->snapshots()->count() >= $server->snapshot_slots) {
                throw new SnapshotSlotsFull('This server already has :count snapshots, as many as it may have. Delete one first.', ['count' => (string) $server->snapshot_slots]);
            }
        };
        $slotsLeft($server);

        $free = $server->storage?->chainsVolumes() === true ? $server->storage->freeBytes() : null;
        if ($free !== null && $free < $server->disk_mib * 1024 * 1024) {
            throw new ProvisioningException('The storage has too little free room: on LVM every snapshot takes as much as the whole disk.');
        }

        // Proxmox's rules: a letter first, then letters, digits, "-" and "_", at most 40 characters.
        $name = 'pmx'.base_convert((string) now()->getTimestampMs(), 10, 36);
        $label = $label === null || trim($label) === '' ? null : trim($label);

        // Together: a request that failed after the task was queued would be sent again.
        return DB::transaction(function () use ($server, $actor, $name, $label, $slotsLeft, $ipAddress): Task {
            $task = $this->tasks->start($server, TaskType::CreateSnapshot, $actor, input: ['name' => $name, 'label' => $label], allowedFrom: [ServerStatus::Active], guard: $slotsLeft);

            AuditLog::record('server.snapshot_requested', $actor, $server, ['hostname' => $server->hostname, 'snapshot' => $name, 'label' => $label], $ipAddress);

            return $task;
        }, attempts: 3);
    }

    /**
     * Queue a rollback: the server's disk and configuration go back to the
     * snapshot, then the panel writes its own state back (docs/adr/0051 §5).
     * Not while an app script runs: the rollback would take its disk away
     * under it, and it runs outside the server's tasks.
     *
     * @throws ProvisioningException
     */
    public function rollback(Server $server, Snapshot $snapshot, User|ApiToken $actor, ?string $ipAddress): Task
    {
        self::ensureActive($server);

        if (AppInstallations::scriptRunning($server)) {
            throw new ProvisioningException('An app script is running on this server: wait until it has finished, or cancel it.');
        }

        self::assertRollback($server, $snapshot);

        // Together: a request that failed after the task was queued would be sent again.
        return DB::transaction(function () use ($server, $snapshot, $actor, $ipAddress): Task {
            $task = $this->tasks->start($server, TaskType::RollbackSnapshot, $actor, input: ['snapshot' => $snapshot->uuid], allowedFrom: [ServerStatus::Active], guard: function (Server $current) use ($snapshot): void {
                self::noAppScript($current);
                self::assertRollback($current, $snapshot);
            });

            AuditLog::record('server.snapshot_rolled_back', $actor, $server, ['hostname' => $server->hostname, 'snapshot' => $snapshot->name, 'label' => $snapshot->label], $ipAddress);

            return $task;
        }, attempts: 3);
    }

    /**
     * Queue deleting a snapshot; also while the server is suspended, to free its storage.
     *
     * @throws ProvisioningException
     */
    public function delete(Server $server, Snapshot $snapshot, User|ApiToken $actor, ?string $ipAddress): Task
    {
        if (! in_array($server->status, [ServerStatus::Active, ServerStatus::Suspended], true)) {
            throw ProvisioningException::notWhile($server);
        }

        // Together: a request that failed after the task was queued would be sent again.
        return DB::transaction(function () use ($server, $snapshot, $actor, $ipAddress): Task {
            $task = $this->tasks->start($server, TaskType::DeleteSnapshot, $actor, input: ['snapshot' => $snapshot->uuid], allowedFrom: [ServerStatus::Active, ServerStatus::Suspended]);

            AuditLog::record('server.snapshot_deleted', $actor, $server, ['hostname' => $server->hostname, 'snapshot' => $snapshot->name, 'label' => $snapshot->label], $ipAddress);

            return $task;
        }, attempts: 3);
    }

    /**
     * Checked under the server's lock too: an app script queued meanwhile would
     * have its disk taken away under it.
     *
     * @throws ProvisioningException
     */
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

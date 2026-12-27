<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One move of a server to another node, cluster or location (docs/adr/0037),
 * kept as its history. While it runs it reserves the target VMID and, for a
 * move to another location, the new addresses (ip_addresses.server_move_id).
 *
 * Nothing is mass-assignable: only ServerMover and the move pipeline write it.
 *
 * @property int $id
 * @property string $uuid
 * @property int $server_id
 * @property int|null $user_id
 * @property ServerMoveKind $kind
 * @property ServerMoveStatus $status
 * @property int $source_location_id
 * @property int $source_cluster_id
 * @property int $source_node_id
 * @property int|null $source_storage_id
 * @property int $source_vmid
 * @property int $target_location_id
 * @property int $target_cluster_id
 * @property int $target_node_id
 * @property int|null $target_storage_id
 * @property int $target_vmid
 * @property bool|null $was_running whether the VM ran when the move began; null until it is known
 * @property Carbon|null $migrated_at when Proxmox finished moving the VM
 * @property Carbon|null $recorded_at when the server was recorded at the target
 * @property Carbon|null $settling_at since when a failed move waits to know whether Proxmox copied its VM (StopMoveMigration)
 * @property Carbon|null $finished_at
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server $server
 * @property-read User|null $user
 * @property-read Location $sourceLocation
 * @property-read Cluster $sourceCluster
 * @property-read Node $sourceNode
 * @property-read Storage|null $sourceStorage
 * @property-read Location $targetLocation
 * @property-read Cluster $targetCluster
 * @property-read Node $targetNode
 * @property-read Storage|null $targetStorage
 */
class ServerMove extends Model
{
    use HasPublicUuid, MassPrunable, RespectsAccessScope;

    public const int KEEP_DAYS = 180;

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()
            ->whereIn('status', [ServerMoveStatus::Succeeded, ServerMoveStatus::Failed])
            ->whereNull('settling_at')
            ->where(fn (Builder $query) => $query->whereNull('migrated_at')->orWhereNotNull('recorded_at'))
            ->whereNotNull('finished_at')
            ->where('finished_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ServerMoveKind::class,
            'status' => ServerMoveStatus::class,
            'source_vmid' => 'integer',
            'target_vmid' => 'integer',
            'was_running' => 'boolean',
            'migrated_at' => 'datetime',
            'recorded_at' => 'datetime',
            'settling_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Ids of the servers whose VM may not be where the panel records it: moved by
     * Proxmox but not recorded at the target yet, or a failed move still settling
     * whether Proxmox copied it (TaskRunner refuses every other task meanwhile).
     *
     * @param  iterable<int>|null  $serverIds  only among these
     * @return list<int>
     */
    public static function unsettledServerIds(?iterable $serverIds = null): array
    {
        $ids = $serverIds === null ? null : (is_array($serverIds) ? $serverIds : iterator_to_array($serverIds, false));

        return array_values(array_unique(array_map('intval', self::query()
            ->when($ids !== null, fn ($query) => $query->whereIn('server_id', $ids))
            ->where(fn ($query) => $query
                ->where(fn ($unrecorded) => $unrecorded->whereNotNull('migrated_at')->whereNull('recorded_at'))
                ->orWhereNotNull('settling_at'))
            ->pluck('server_id')
            ->all())));
    }

    /**
     * VMIDs of a cluster that moves still hold: the target VMID of a move into
     * it that is not recorded yet. Drift reports and adoption leave them alone,
     * and new servers do not get them.
     *
     * @return list<int>
     */
    public static function heldVmids(Cluster $cluster): array
    {
        return array_values(array_map('intval', self::query()
            ->where('target_cluster_id', $cluster->id)
            ->whereNull('recorded_at')
            ->where(fn ($query) => $query
                ->whereIn('status', [ServerMoveStatus::Queued, ServerMoveStatus::Running])
                ->orWhere(fn ($failed) => $failed
                    ->where('status', ServerMoveStatus::Failed)
                    ->where(fn ($held) => $held->whereNotNull('migrated_at')->orWhereNotNull('settling_at'))))
            ->pluck('target_vmid')
            ->all()));
    }

    /**
     * The move's task failed. Before Proxmox moved the VM the server is still
     * where it was, so the addresses held for it are free again; once moved,
     * they stay reserved so an administrator can finish the move (docs/adr/0037 §7).
     */
    public function markFailed(string $message, bool $settling = false): void
    {
        // A note already on a settling move (a VM the stopped copy left at the
        // target, with how to remove it) stays after the failure's message.
        $error = $message;
        $note = trim((string) $this->error);
        if ($settling && $note !== '' && ! str_contains($note, $message)) {
            $error = rtrim($message).(preg_match('/[.!?]$/', rtrim($message)) === 1 ? ' ' : '. ').$note;
        } elseif ($settling && $note !== '') {
            $error = $note;
        }

        $this->forceFill([
            'status' => ServerMoveStatus::Failed,
            'error' => $error,
            'finished_at' => now(),
            'settling_at' => $settling && $this->migrated_at === null ? now() : null,
        ])->save();

        if ($this->settling_at === null) {
            $this->releaseUnmoved();
        }

        AuditLog::record('server.move_failed', $this->user, $this->server, ['hostname' => $this->server->hostname, 'kind' => $this->kind->value, 'error' => $message, 'moved' => $this->migrated_at !== null]);
    }

    /**
     * Whether Proxmox copied the VM of a failed move is known now: moved, it
     * keeps its target for *Finish the move*; not moved, the target VMID and
     * the addresses held for it are free again.
     */
    public function settled(): void
    {
        if ($this->settling_at === null) {
            return;
        }

        // A worker may have copied the VM since this instance was loaded.
        DB::transaction(function (): void {
            $current = self::query()->lockForUpdate()->findOrFail($this->id);
            if ($current->settling_at === null) {
                return;
            }
            $current->forceFill(['settling_at' => null])->save();
            $current->releaseUnmoved();
        });
        $this->refresh();
    }

    private function releaseUnmoved(): void
    {
        if ($this->migrated_at === null && $this->recorded_at === null) {
            IpAddress::query()->where('server_move_id', $this->id)->update(['server_move_id' => null]);
        }
    }

    /**
     * Moves still running, ones Proxmox finished that a new move task still has to
     * finish, and failed ones Proxmox may still be copying (moves:recheck settles them).
     *
     * @param  Builder<self>  $query
     */
    public function scopeUnfinished(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereIn('status', [ServerMoveStatus::Queued, ServerMoveStatus::Running])
            ->orWhere(fn (Builder $query) => $query->where('status', ServerMoveStatus::Failed)->whereNotNull('migrated_at')->whereNull('recorded_at'))
            ->orWhere(fn (Builder $query) => $query->where('status', ServerMoveStatus::Failed)->whereNotNull('settling_at')));
    }

    /**
     * Whether Proxmox has moved the VM but the panel's own steps did not all
     * finish: a new move task can finish it (docs/adr/0037 §7).
     */
    public function canFinish(): bool
    {
        return $this->status === ServerMoveStatus::Failed && $this->settling_at === null && $this->migrated_at !== null;
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function sourceLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'source_location_id');
    }

    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function sourceCluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class, 'source_cluster_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function sourceNode(): BelongsTo
    {
        // Also a node removed from the panel since (docs/adr/0057).
        return $this->belongsTo(Node::class, 'source_node_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Storage, $this>
     */
    public function sourceStorage(): BelongsTo
    {
        return $this->belongsTo(Storage::class, 'source_storage_id');
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function targetLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'target_location_id');
    }

    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function targetCluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class, 'target_cluster_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function targetNode(): BelongsTo
    {
        // Also a node removed from the panel since (docs/adr/0057).
        return $this->belongsTo(Node::class, 'target_node_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Storage, $this>
     */
    public function targetStorage(): BelongsTo
    {
        return $this->belongsTo(Storage::class, 'target_storage_id');
    }

    /**
     * The new addresses a move to another location holds until it is recorded.
     *
     * @return HasMany<IpAddress, $this>
     */
    public function reservedAddresses(): HasMany
    {
        return $this->hasMany(IpAddress::class)->orderByDesc('is_primary')->orderBy('id');
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * Its part of an administrator's resource scope (docs/adr/0067 §2.3).
     *
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('server_id'), fn ($servers) => $servers->select('id')->from('servers')->whereIn('node_id', $scope->nodes));
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\BackupKind;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A backup the panel took of a server's VM with vzdump (docs/adr/0051 §4).
 * Proxmox holds it on a storage ticked *Use for backups*. Written only by
 * the backup pipelines once Proxmox has the file, never mass-assigned.
 *
 * @property int $id
 * @property string $uuid
 * @property int $server_id
 * @property int $cluster_id
 * @property int|null $node_id the node it was taken on; with a storage that is not shared, the only node that reaches it
 * @property string $storage the storage's name
 * @property string $volume Proxmox's volume id
 * @property int $vmid the VMID it was taken of
 * @property BackupKind $kind
 * @property string|null $label the customer's or administrator's text
 * @property int|null $size_bytes
 * @property Carbon|null $checked_at when its storage was last compared with it (docs/adr/0107)
 * @property Carbon|null $missing_since since when the storage no longer lists it
 * @property bool|null $verified Proxmox Backup Server: whether the last verification passed; null: never verified
 * @property bool $is_encrypted
 * @property bool $is_protected
 * @property int|null $os_template_id the server's OS template when it was taken
 * @property string $hostname the server's hostname when it was taken
 * @property int $disk_mib the server's disk size when it was taken
 * @property int|null $task_id the task that took it
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server $server
 * @property-read Cluster $cluster
 * @property-read Node|null $node
 * @property-read OsTemplate|null $osTemplate
 * @property-read Task|null $task
 */
class Backup extends Model
{
    use HasPublicUuid, RespectsAccessScope;

    /** @return HasMany<BackupExport,$this> */
    public function exports(): HasMany
    {
        return $this->hasMany(BackupExport::class);
    }

    public function isPinned(): bool
    {
        return $this->exports()->whereIn('status', ['queued', 'running'])->exists()
            || DB::table('backup_downloads')->where('backup_id', $this->id)->where('pinned_until', '>', now())->exists();
    }

    /**
     * What its storage says of it, for administrators.
     *
     * @return array{checked_at: string|null, missing_since: string|null, verified: bool|null, encrypted: bool, protected: bool}
     */
    public function condition(): array
    {
        return [
            'checked_at' => $this->checked_at?->toIso8601String(),
            'missing_since' => $this->missing_since?->toIso8601String(),
            'verified' => $this->verified,
            'encrypted' => $this->is_encrypted,
            'protected' => $this->is_protected,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => BackupKind::class,
            'size_bytes' => 'integer',
            'checked_at' => 'datetime',
            'missing_since' => 'datetime',
            'verified' => 'boolean',
            'is_encrypted' => 'boolean',
            'is_protected' => 'boolean',
            'vmid' => 'integer',
            'disk_mib' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /**
     * @return BelongsTo<OsTemplate, $this>
     */
    public function osTemplate(): BelongsTo
    {
        return $this->belongsTo(OsTemplate::class);
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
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

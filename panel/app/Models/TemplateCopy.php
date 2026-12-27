<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\TemplateCopyStatus;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One copy of a VM template to another node of its cluster: cloned on the
 * template's node, moved to the target node's storage and turned into a
 * template there (TemplateCopier). Its VMID is held until it has finished.
 *
 * @property int $id
 * @property string $uuid
 * @property int $cluster_id
 * @property int|null $source_template_id
 * @property int $source_node_id
 * @property int $source_vmid
 * @property int $target_node_id
 * @property string $target_storage
 * @property string|null $name
 * @property int $vmid the copy's VMID
 * @property TemplateCopyStatus $status
 * @property string|null $stage clone, migrate, convert or record
 * @property string|null $upid the Proxmox task of the stage, while it runs
 * @property string|null $error
 * @property int|null $user_id
 * @property Carbon|null $abandon_requested_at
 * @property Carbon|null $deadline_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Cluster $cluster
 * @property-read ProxmoxTemplate|null $sourceTemplate
 * @property-read Node $sourceNode
 * @property-read Node $targetNode
 * @property-read User|null $user
 */
class TemplateCopy extends Model
{
    use HasPublicUuid, RespectsAccessScope;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TemplateCopyStatus::class,
            'source_vmid' => 'integer',
            'vmid' => 'integer',
            'deadline_at' => 'datetime',
            'abandon_requested_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * VMIDs of copies not finished yet: new servers and moves must not take them.
     *
     * @return list<int>
     */
    public static function heldVmids(Cluster $cluster): array
    {
        return array_values(array_map('intval', self::query()
            ->where('cluster_id', $cluster->id)
            ->busy()
            ->pluck('vmid')
            ->all()));
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeBusy(Builder $query): void
    {
        $query->whereIn('status', [TemplateCopyStatus::Queued, TemplateCopyStatus::Running]);
    }

    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class)->withTrashed();
    }

    /**
     * @return BelongsTo<ProxmoxTemplate, $this>
     */
    public function sourceTemplate(): BelongsTo
    {
        return $this->belongsTo(ProxmoxTemplate::class, 'source_template_id');
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function sourceNode(): BelongsTo
    {
        return $this->belongsTo(Node::class, 'source_node_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function targetNode(): BelongsTo
    {
        return $this->belongsTo(Node::class, 'target_node_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Its part of an administrator's resource scope (docs/adr/0067 §2.3).
     *
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('source_node_id'), $scope->nodes);
    }
}

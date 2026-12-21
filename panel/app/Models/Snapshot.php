<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A snapshot the panel took of a server's VM (docs/adr/0051 §3): disk and
 * configuration, no RAM. Proxmox holds it on the VM's storage. Written only
 * by SnapshotPipeline, never mass-assigned.
 *
 * @property int $id
 * @property string $uuid
 * @property int $server_id
 * @property string $name Proxmox's snapname
 * @property string|null $label the customer's or administrator's text
 * @property int|null $task_id the task that took it
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server $server
 * @property-read Task|null $task
 */
class Snapshot extends Model
{
    use HasPublicUuid, RespectsAccessScope;

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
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

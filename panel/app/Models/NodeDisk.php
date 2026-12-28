<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\SmartState;
use App\Enums\StorageHealth;
use App\Models\Concerns\RespectsAccessScope;
use App\Proxmox\Data\DiskSmart;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A physical disk of a node, written by the cluster sync (docs/adr/0047).
 * Disks no longer reported are kept with is_present false.
 *
 * @phpstan-import-type HealthProblem from Storage
 * @phpstan-import-type SmartDetails from DiskSmart
 *
 * @property int $id
 * @property int $node_id
 * @property string $devpath
 * @property string|null $model
 * @property string|null $serial
 * @property string|null $type ssd, hdd, nvme, usb…
 * @property int|null $size_bytes
 * @property string|null $used what Proxmox says uses it (LVM, ZFS, partitions…)
 * @property string|null $smart smartctl's overall result (PASSED, FAILED, OK, UNKNOWN)
 * @property int|null $wearout rated life left in per cent (SSDs and NVMe)
 * @property int|null $temperature_celsius from SMART, when it could be read (docs/adr/0059 §2)
 * @property StorageHealth $health
 * @property list<HealthProblem>|null $health_problems
 * @property bool $is_present
 * @property string|null $vendor
 * @property SmartState|null $smart_state null until the next reading (docs/adr/0101)
 * @property Carbon|null $smart_read_at
 * @property SmartDetails|null $smart_details only the counters the disk reports
 * @property Carbon|null $appeared_at null for a disk of the node's first reading
 * @property Carbon|null $missing_since
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Node $node
 */
class NodeDisk extends Model
{
    use RespectsAccessScope;

    /** How long a disk that appeared is marked as new. */
    public const int NEW_DAYS = 7;

    /**
     * What the pages show of it.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'id' => $this->id,
            'devpath' => $this->devpath,
            'vendor' => $this->vendor,
            'model' => $this->model,
            'serial' => $this->serial,
            'type' => $this->type,
            'size_bytes' => $this->size_bytes,
            'used' => $this->used,
            'smart' => $this->smart,
            'smart_state' => $this->smart_state?->value,
            'smart_read_at' => $this->smart_read_at?->toIso8601String(),
            'smart_details' => (object) ($this->smart_details ?? []),
            'wearout' => $this->wearout,
            'temperature_celsius' => $this->temperature_celsius,
            'health' => $this->health->value,
            'health_problems' => $this->health_problems ?? [],
            'is_present' => $this->is_present,
            'is_new' => $this->is_present && $this->appeared_at !== null && $this->appeared_at->gt(now()->subDays(self::NEW_DAYS)),
            'appeared_at' => $this->appeared_at?->toIso8601String(),
            'missing_since' => $this->missing_since?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'wearout' => 'integer',
            'temperature_celsius' => 'integer',
            'health' => StorageHealth::class,
            'health_problems' => 'array',
            'is_present' => 'boolean',
            'smart_state' => SmartState::class,
            'smart_read_at' => 'datetime',
            'smart_details' => 'array',
            'appeared_at' => 'datetime',
            'missing_since' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /**
     * Its part of an administrator's resource scope (docs/adr/0067 §2.3).
     *
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('node_id'), $scope->nodes);
    }
}

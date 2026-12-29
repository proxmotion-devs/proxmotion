<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\StorageHealth;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A backup or replication job set up on Proxmox itself, as the last sync read it (docs/adr/0111).
 *
 * @phpstan-import-type HealthProblem from Storage
 *
 * @phpstan-type Archives array{run: int, guests: list<int>, expected: int|null, missing: list<int>, checked_at: int|null}
 *
 * @property int $id
 * @property int $cluster_id
 * @property int|null $node_id a replication's source node
 * @property string $kind backup or replication
 * @property string $external_id Proxmox's ID of the job
 * @property string|null $name
 * @property string|null $schedule
 * @property bool $enabled
 * @property string|null $storage
 * @property string|null $mode
 * @property string|null $target a replication's target node
 * @property list<int> $guests VMIDs of the resource pool it covers
 * @property Carbon|null $next_run_at
 * @property Carbon|null $due_at the planned start no run was seen for yet
 * @property bool $is_running
 * @property bool $is_overdue
 * @property Carbon|null $last_attempt_at
 * @property Carbon|null $last_success_at
 * @property Carbon|null $last_failure_at
 * @property int|null $last_duration seconds
 * @property string|null $last_error
 * @property Archives|null $archives
 * @property StorageHealth $health
 * @property list<HealthProblem>|null $health_problems
 * @property Carbon|null $checked_at
 * @property-read Cluster $cluster
 * @property-read Node|null $node
 */
class BackupJob extends Model
{
    use RespectsAccessScope;

    public const string BACKUP = 'backup';

    public const string REPLICATION = 'replication';

    protected $attributes = ['guests' => '[]', 'health' => 'unknown', 'enabled' => true, 'is_running' => false, 'is_overdue' => false];

    public function label(): string
    {
        return $this->name ?? $this->external_id;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean', 'guests' => 'array', 'next_run_at' => 'datetime', 'due_at' => 'datetime',
            'is_running' => 'boolean', 'is_overdue' => 'boolean', 'last_attempt_at' => 'datetime', 'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime', 'last_duration' => 'integer', 'archives' => 'array',
            'health' => StorageHealth::class, 'health_problems' => 'array', 'checked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Cluster, $this> */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class);
    }

    /** @return BelongsTo<Node, $this> */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /** @return HasMany<BackupJobRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(BackupJobRun::class)->orderByDesc('started_at')->orderByDesc('id');
    }

    /** @param  Builder<static>  $query */
    public function scopeNeedsAttention(Builder $query): void
    {
        $query->whereIn('health', [StorageHealth::Warning, StorageHealth::Critical])
            ->whereIn('cluster_id', Cluster::query()->select('id'));
    }

    /** @param  Builder<static>  $query */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('cluster_id'), $scope->clusters)
            ->where(fn (Builder $query) => $query->whereNull($query->qualifyColumn('node_id'))->orWhereIn($query->qualifyColumn('node_id'), $scope->nodes));
    }
}

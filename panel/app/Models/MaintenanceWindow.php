<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\MaintenanceWindowStatus;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One planned maintenance of a node (docs/adr/0100). Only NodeMaintenance
 * writes it.
 *
 * @property int $id
 * @property string $uuid
 * @property int $node_id
 * @property int|null $user_id
 * @property MaintenanceWindowStatus $status
 * @property string|null $reason
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property bool $evacuate
 * @property int $concurrency
 * @property bool $auto_finish
 * @property bool $was_maintenance whether the node was in maintenance already, so the end leaves it there
 * @property array{storages: list<string>, bridges: list<string>, manager: string|null, kernel: string|null}|null $before
 * @property list<array{key: string, state: string, text: string, params: array<string, string>}>|null $checks
 * @property array{key: string, params?: array<string, string>}|null $note why something of it did not happen
 * @property int|null $bulk_operation_id
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $overdue_at when the panel told that it did not end in time
 * @property Carbon|null $created_at
 * @property-read Node $node
 * @property-read User|null $user
 * @property-read BulkOperation|null $bulkOperation
 */
class MaintenanceWindow extends Model
{
    use HasPublicUuid, RespectsAccessScope;

    protected function casts(): array
    {
        return [
            'status' => MaintenanceWindowStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'evacuate' => 'boolean',
            'concurrency' => 'integer',
            'auto_finish' => 'boolean',
            'was_maintenance' => 'boolean',
            'before' => 'array',
            'checks' => 'array',
            'note' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'overdue_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Node, $this> */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<BulkOperation, $this> */
    public function bulkOperation(): BelongsTo
    {
        return $this->belongsTo(BulkOperation::class);
    }

    /** @param Builder<static> $query */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('node_id'), $scope->nodes);
    }
}

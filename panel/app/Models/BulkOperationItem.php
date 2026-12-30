<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BulkItemStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One server of a bulk operation (docs/adr/0093).
 *
 * @property int $id
 * @property int $bulk_operation_id
 * @property int $position
 * @property int|null $server_id
 * @property string $hostname
 * @property BulkItemStatus $status
 * @property int|null $target_node_id
 * @property string|null $target_storage
 * @property int|null $task_id
 * @property int|null $server_move_id
 * @property int $attempts
 * @property Carbon|null $retry_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string|null $error an English key
 * @property array<string, string>|null $error_parameters
 * @property-read Server|null $server
 * @property-read Node|null $targetNode
 * @property-read Task|null $task
 * @property-read ServerMove|null $move
 */
class BulkOperationItem extends Model
{
    protected function casts(): array
    {
        return [
            'status' => BulkItemStatus::class,
            'retry_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'error_parameters' => 'array',
        ];
    }

    /** @return BelongsTo<BulkOperation, $this> */
    public function operation(): BelongsTo
    {
        return $this->belongsTo(BulkOperation::class, 'bulk_operation_id');
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Node, $this> */
    public function targetNode(): BelongsTo
    {
        return $this->belongsTo(Node::class, 'target_node_id')->withTrashed();
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<ServerMove, $this> */
    public function move(): BelongsTo
    {
        return $this->belongsTo(ServerMove::class, 'server_move_id');
    }
}

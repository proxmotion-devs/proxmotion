<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $position
 * @property int|null $server_id
 * @property int|null $task_id
 * @property int $attempts
 * @property Carbon|null $retry_at
 * @property string|null $error
 * @property bool $waiting_for_cluster
 * @property array<string, string>|null $error_parameters
 * @property-read Server|null $server
 * @property-read Task|null $task
 */
class ProvisioningBatchItem extends Model
{
    protected $fillable = ['position'];

    protected function casts(): array
    {
        return ['retry_at' => 'datetime', 'error_parameters' => 'array', 'waiting_for_cluster' => 'boolean'];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}

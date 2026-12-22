<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A bounded, sanitized sample of one occurrence of an error (docs/adr/0073).
 *
 * @property int $id
 * @property int $error_group_id
 * @property string $event_uuid
 * @property string|null $event_key keeps one failure seen by several observers from counting twice
 * @property string|null $correlation_id
 * @property string|null $release
 * @property string|null $task_uuid
 * @property string|null $stage
 * @property array<string, string>|null $parameters
 * @property string|null $sample
 * @property Carbon $occurred_at
 */
class ErrorOccurrence extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['parameters' => 'array', 'occurred_at' => 'datetime'];
    }
}

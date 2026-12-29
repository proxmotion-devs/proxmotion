<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One node's part of a run of a Proxmox backup job: a vzdump task (docs/adr/0111 §2).
 *
 * @property int $id
 * @property int $backup_job_id
 * @property string $upid
 * @property string $node
 * @property Carbon $started_at
 * @property Carbon|null $ended_at null while it runs
 * @property bool|null $ok
 * @property string|null $error
 */
class BackupJobRun extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime', 'ok' => 'boolean'];
    }
}

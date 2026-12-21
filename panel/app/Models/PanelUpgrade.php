<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One run of proxmotion:upgrade that changed something (docs/adr/0069 §3),
 * written only by that command. Panel backups leave this table out.
 *
 * @property int $id
 * @property string|null $from_version
 * @property string $to_version
 * @property string $status running, succeeded or failed
 * @property int $migrations how many migrations it ran
 * @property string|null $backup_uuid its pre-update panel backup
 * @property string|null $error
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PanelUpgrade extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'migrations' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}

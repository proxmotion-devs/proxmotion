<?php

declare(strict_types=1);

namespace App\Jobs\PanelBackups;

use Illuminate\Support\Facades\Cache;

/** The operation the Panel backups page shows as waiting or running. */
final class PendingWork
{
    public const string KEY = 'panel-backups:pending';

    /** @return 'queued'|'running'|null */
    public static function state(): ?string
    {
        return match (Cache::get(self::KEY)['state'] ?? null) {
            'queued' => 'queued',
            'running' => 'running',
            default => null,
        };
    }
}

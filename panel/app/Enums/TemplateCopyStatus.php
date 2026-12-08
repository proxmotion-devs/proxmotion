<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * queued → running → succeeded | failed.
 */
enum TemplateCopyStatus: string
{
    case Queued = 'queued';

    case Running = 'running';

    case Succeeded = 'succeeded';

    case Failed = 'failed';

    public function isBusy(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }
}

<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a suspended server is kept off (docs/adr/0058).
 */
enum SuspendMode: string
{
    /** A clean shutdown from inside, the power cut once the shutdown timeout has passed. */
    case Shutdown = 'shutdown';

    /** Paused: its memory stays on the node and it carries on where it was once unsuspended. */
    case Pause = 'pause';
}

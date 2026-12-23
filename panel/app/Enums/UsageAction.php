<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What the panel does when a server exceeds its traffic quota or a usage
 * limit (docs/adr/0039). Traffic quotas offer none,
 * throttle and suspend; usage limits none, stop and suspend.
 */
enum UsageAction: string
{
    /** Only recorded and shown (and sent as server.usage_exceeded). */
    case None = 'none';

    /** Shut down from inside, the power cut after the shutdown timeout (docs/adr/0058); the customer may start the server again. */
    case Stop = 'stop';

    /** A lower port speed until the quota renews or is raised (docs/adr/0087); traffic quotas only. */
    case Throttle = 'throttle';

    case Suspend = 'suspend';
}

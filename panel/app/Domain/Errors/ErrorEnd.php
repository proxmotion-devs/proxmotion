<?php

declare(strict_types=1);

namespace App\Domain\Errors;

/**
 * How it is known that an error is over (docs/adr/0073 §2). Only Success and
 * Check confirm it; the others say so.
 */
enum ErrorEnd: string
{
    /** The operation that failed succeeded. */
    case Success = 'success';

    /** A check of what was wrong passed. */
    case Check = 'check';

    /** Nothing reports a success of it, but it did not happen again. */
    case Quiet = 'quiet';

    /** What it was about no longer exists or is switched off. */
    case Gone = 'gone';
}

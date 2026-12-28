<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use RuntimeException;

/** Why a reading gave nothing (docs/adr/0109 §4). */
final class ExtensionFailure extends RuntimeException
{
    /** The device did not answer. */
    public const string UNREACHABLE = 'unreachable';

    /** The device refused the user name or password. */
    public const string DENIED = 'denied';

    /** The extension says it could not read the device. */
    public const string FAILED = 'failed';

    /** The extension itself is broken: an uncaught error, a wrong answer, too slow or too large. */
    public const string CRASHED = 'crashed';

    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct(mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($message))), 0, 500));
    }
}

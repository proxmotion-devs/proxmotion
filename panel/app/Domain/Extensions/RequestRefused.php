<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use RuntimeException;

/** A request of an extension the panel does not send. */
final class RequestRefused extends RuntimeException {}

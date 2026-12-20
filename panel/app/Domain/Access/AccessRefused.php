<?php

declare(strict_types=1);

namespace App\Domain\Access;

use RuntimeException;

/**
 * Why an administrator may not change another one's access (docs/adr/0067
 * §1.7, §1.8). The message is an English translation key.
 */
final class AccessRefused extends RuntimeException {}

<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use RuntimeException;

/** Why a maintenance window cannot be planned, cancelled or ended now: an English key. */
final class MaintenanceRefused extends RuntimeException {}

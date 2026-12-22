<?php

declare(strict_types=1);

namespace App\Support\Time;

use App\Domain\Settings\PanelSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The time zone of *Panel settings > General* (docs/adr/0077): what
 * administrators read, the backup window and the traffic months follow it.
 * The database keeps UTC (`app.timezone`), which must never change.
 */
final class PanelTime
{
    public static function zone(): string
    {
        $zone = (string) PanelSettings::get('timezone');

        return in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC';
    }

    public static function local(CarbonInterface $time): CarbonImmutable
    {
        return CarbonImmutable::instance($time)->setTimezone(self::zone());
    }
}

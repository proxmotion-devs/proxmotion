<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Settings\PanelSettings;
use App\Support\Network\Cidr;

/**
 * The addresses and networks the staff panel may be opened from
 * (docs/adr/0080). An empty list means everywhere.
 */
final class PanelNetworks
{
    /**
     * @return list<string>
     */
    public static function list(): array
    {
        $networks = PanelSettings::get('panel_networks');

        return is_array($networks) ? array_values(array_filter($networks, is_string(...))) : [];
    }

    public static function allows(?string $address): bool
    {
        $networks = self::list();

        return $networks === [] || self::contains($networks, $address);
    }

    /**
     * @param  list<string>  $networks
     */
    public static function contains(array $networks, ?string $address): bool
    {
        $address = self::plain($address);

        if ($address === null) {
            return false;
        }

        foreach ($networks as $network) {
            $cidr = str_contains($network, '/') ? $network : $network.(str_contains($network, ':') ? '/128' : '/32');

            if (Cidr::isValid($cidr) && Cidr::parse($cidr)->contains($address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A web server listening on IPv6 may report IPv4 clients as
     * ::ffff:203.0.113.7; the list names them by their IPv4 address.
     */
    private static function plain(?string $address): ?string
    {
        $packed = $address === null ? false : @inet_pton($address);

        if ($packed === false) {
            return null;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return (string) inet_ntop($packed);
    }
}

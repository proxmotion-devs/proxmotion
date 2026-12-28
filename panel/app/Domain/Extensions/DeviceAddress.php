<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Domain\Backups\StorageConnection;
use RuntimeException;

/** Looks up a device once and refuses the panel itself (docs/adr/0109 §3). */
class DeviceAddress
{
    /** @throws RuntimeException */
    public function of(string $host): string
    {
        $address = StorageConnection::address($host);
        if (in_array(inet_pton($address), array_map(inet_pton(...), $this->own()), true)) {
            throw new RuntimeException('This is the panel itself.');
        }

        return $address;
    }

    /** @return list<string> the addresses of this machine or container */
    protected function own(): array
    {
        $found = [];
        foreach (net_get_interfaces() ?: [] as $interface) {
            foreach ($interface['unicast'] ?? [] as $entry) {
                if (is_string($entry['address'] ?? null) && filter_var($entry['address'], FILTER_VALIDATE_IP) !== false) {
                    $found[] = $entry['address'];
                }
            }
        }

        return $found;
    }
}

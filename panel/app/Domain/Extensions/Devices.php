<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Models\Extension;
use App\Models\ExtensionDevice;
use Illuminate\Support\Facades\DB;

/**
 * The devices administrators enter for an extension (docs/adr/0109 §9). Every
 * change ends the claim of a running reading, whose result is then dropped.
 *
 * @phpstan-type Entered array{name: string, host: string, port: int, username: string|null, password: string|null, public_key: string|null, node_id: int|null, location_id: int|null, settings: array<string, mixed>, is_enabled: bool}
 */
final class Devices
{
    /** @param Entered $entered */
    public function save(Extension $extension, ?ExtensionDevice $device, array $entered): ExtensionDevice
    {
        return DB::transaction(function () use ($extension, $device, $entered): ExtensionDevice {
            $device = $device === null ? (new ExtensionDevice)->forceFill(['extension_id' => $extension->id]) : ExtensionDevice::query()->lockForUpdate()->findOrFail($device->id);
            if ($entered['password'] === null) {
                unset($entered['password']); // An empty field keeps the password.
            }
            // Another device answers at another address: what the extension remembered is not its own.
            $moved = $device->exists && ($device->host !== $entered['host'] || $device->port !== $entered['port']);
            $device->forceFill([
                ...$entered, ...($moved ? ['state' => null] : []),
                'status' => ExtensionDevice::WAITING, 'error' => null, 'claimed_until' => null, 'next_read_at' => now(),
            ])->save();

            return $device;
        });
    }

    /** Puts the device first in line; the next run of `extensions:collect` reads it. */
    public function readSoon(ExtensionDevice $device): void
    {
        ExtensionDevice::query()->whereKey($device->id)->toBase()->update(['next_read_at' => now()->subDay()]);
    }

    /** Whether a new password is needed: the saved one is only ever sent to the device it was entered for. */
    public static function needsPassword(ExtensionManifest $manifest, ?ExtensionDevice $device, string $host, int $port, ?string $publicKey): bool
    {
        return $manifest->auth !== 'none' && ($device === null || $device->password === null
            || $device->host !== $host || $device->port !== $port || $device->public_key !== $publicKey);
    }
}

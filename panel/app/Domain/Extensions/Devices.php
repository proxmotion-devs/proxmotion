<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Domain\Energy\EnergyRecorder;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The devices administrators enter for an extension (docs/adr/0109 §9). Every
 * change ends the claim of a running reading, whose result is then dropped.
 *
 * @phpstan-type Entered array{name: string, host: string, port: int, username: string|null, password: string|null, public_key: string|null, node_id: int|null, location_id: int|null, responsible_id: int|null, settings: array<string, mixed>, is_enabled: bool}
 */
final class Devices
{
    /**
     * @param  ExtensionManifest  $manifest  of the version the entries were checked against
     * @param  Entered  $entered
     */
    public function save(Extension $extension, ExtensionManifest $manifest, ?ExtensionDevice $device, array $entered): ExtensionDevice
    {
        return DB::transaction(function () use ($extension, $manifest, $device, $entered): ExtensionDevice {
            // Uninstalled or updated since: credentials must not come back, nor settings of another version. The extension is always locked before its devices.
            $current = Extension::query()->lockForUpdate()->find($extension->id);
            if ($manifest->scheme === null || $current?->current_version_id === null || $current->current_version_id !== $extension->current_version_id) {
                throw ValidationException::withMessages(['name' => __('The extension was changed meanwhile. Reload the page and try again.')]);
            }
            $device = $device === null ? (new ExtensionDevice)->forceFill(['extension_id' => $extension->id]) : ExtensionDevice::query()->lockForUpdate()->findOrFail($device->id);
            if ($entered['password'] === null && $manifest->auth !== 'none') {
                // Checked again under the lock: someone else may have changed the address and the password.
                if (self::needsPassword($manifest, $device->exists ? $device : null, $entered['host'], $entered['port'], $entered['public_key'])) {
                    throw ValidationException::withMessages(['password' => __('Enter the password again: the address or the key of the device changed.')]);
                }
                unset($entered['password']); // An empty field keeps the password.
            }
            // Another device answers at another address: what the extension remembered is not its own.
            $moved = $device->exists && ($device->host !== $entered['host'] || $device->port !== $entered['port'] || $device->public_key !== $entered['public_key']);
            $device->forceFill([
                ...$entered, ...($moved ? ['state' => null, 'limit_problems' => null, 'events' => null, ...EnergyRecorder::BOUNDARY] : []),
                'status' => ExtensionDevice::WAITING, 'error' => null, 'claimed_until' => null, 'read_requested' => false, 'next_read_at' => now(),
            ])->save();

            return $device;
        });
    }

    /** Puts the device first in line; the next run of `extensions:collect` reads it. */
    public function readSoon(ExtensionDevice $device): void
    {
        // A made-up due date in the past would raise an overdue warning on System health.
        ExtensionDevice::query()->whereKey($device->id)->toBase()->update(['next_read_at' => now(), 'read_requested' => true]);
    }

    /** Whether a new password is needed: the saved one is only ever sent to the device it was entered for. */
    public static function needsPassword(ExtensionManifest $manifest, ?ExtensionDevice $device, string $host, int $port, ?string $publicKey): bool
    {
        return $manifest->auth !== 'none' && ($device === null || $device->password === null
            || $device->host !== $host || $device->port !== $port || $device->public_key !== $publicKey);
    }
}

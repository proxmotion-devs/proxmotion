<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Enums\StorageHealth;
use App\Models\Extension;
use App\Models\ExtensionDevice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads the devices of extensions (docs/adr/0109 §9). `extensions:collect`
 * starts one every minute; at most SLOTS work next to each other, never in the
 * queue, so that a slow device holds up no server.
 */
final readonly class DeviceReader
{
    public const int SLOTS = 4;

    /** How long one run starts new readings. */
    private const int SECONDS = 480;

    /** After a refused password: asking every minute could lock the account of the device. */
    private const int DENIED_SECONDS = 3600;

    public function __construct(
        private Extensions $extensions,
        private ExtensionProcess $process,
        private DeviceHistory $history,
        private DeviceAlerts $alerts,
        private Publishers $publishers,
    ) {}

    /** Reads what is due. Returns how many devices were read, or null when enough others do that already. */
    public function collect(): ?int
    {
        for ($slot = 1; $slot <= self::SLOTS; $slot++) {
            // Outlives the last reading, which may take as long as a manifest allows.
            $lock = Cache::lock("read-extension-devices:{$slot}", self::SECONDS + 420);
            if ($lock->get()) {
                try {
                    return $this->work();
                } finally {
                    $lock->release();
                }
            }
        }

        return null;
    }

    private function work(): int
    {
        $this->alerts->retry();
        $read = 0;
        $failed = [];
        $end = hrtime(true) + self::SECONDS * 1_000_000_000;
        while (hrtime(true) < $end) {
            $device = $this->due()->whereKeyNot($failed)->with('extension')->orderByDesc('read_requested')->orderBy('next_read_at')->orderBy('id')->first();
            if ($device === null) {
                break;
            }
            try {
                if ($this->read($device)) {
                    $read++;
                }
            } catch (Throwable $e) {
                // Its claim ends by itself; the others go on. Without a claim it is still due: left to the next run.
                $failed[] = $device->id;
                report($e);
            }
        }

        return $read;
    }

    /** @return Builder<ExtensionDevice> */
    private function due(): Builder
    {
        return ExtensionDevice::query()->monitored()->where('next_read_at', '<=', now())
            ->where(fn (Builder $query) => $query->whereNull('claimed_until')->orWhere('claimed_until', '<=', now()));
    }

    /** Reads one device that is due, unless another process took it first. */
    public function read(ExtensionDevice $device): bool
    {
        $version = $device->extension->currentVersion;
        try {
            $manifest = $version?->parsedManifest();
        } catch (InvalidExtension) {
            $manifest = null;
        }
        $claim = now()->addSeconds(($manifest->timeoutSeconds ?? 0) + 60)->startOfSecond();
        $token = bin2hex(random_bytes(8));
        $taken = $this->due()->whereKey($device->id)
            ->whereHas('extension', fn (Builder $query) => $query->where('current_version_id', $version?->id))->toBase()->update([
                'read_requested' => false, 'claim' => $token, 'claimed_until' => $claim, 'attempted_at' => now(), 'next_read_at' => now()->addSeconds($manifest->intervalSeconds ?? 3600),
            ]);
        if ($taken !== 1) {
            return false;
        }

        // As it is now: the address may have been changed since it was listed.
        $device = ExtensionDevice::query()->findOrFail($device->id);
        try {
            if ($version === null || $manifest === null || ! $manifest->isSupported() || ! $manifest->fitsPanel((string) config('proxmotion.version'))) {
                throw new InvalidExtension(['It was not made for this version of the panel.']);
            }
            if ($this->publishers->refusal($device->extension->public_key, $version->digest) !== null) {
                throw new InvalidExtension(['The extension may no longer run. Its page says why.']);
            }
            $settings = DeviceSettings::of($manifest, $device->settings);
            if ($settings->missing !== []) {
                throw new InvalidExtension(['The device needs settings. Edit it.']);
            }
            $directory = $this->extensions->files($version, $device->extension->key);
            $connection = new DeviceConnection($manifest, $device->host, $device->port, (string) $device->username, (string) $device->password, $device->public_key);
            $found = $this->process->collect($directory, $manifest, $connection, $settings->values, $device->state ?? [])->forDisplay($connection);
            $changes = [
                'status' => ExtensionDevice::OK, 'error' => null, 'read_at' => now(), 'device' => $found->device, 'components' => $found->components,
                'translations' => DevicePages::translations($directory, $version, $found),
                'metrics' => $found->metrics, 'state' => $found->state, 'events' => $found->events,
            ];
        } catch (ExtensionFailure $e) {
            $found = null;
            // The extension may repeat what the device answered.
            $changes = ['status' => $e->kind, 'error' => $connection->publicText($e->getMessage())];
            if ($e->kind === ExtensionFailure::DENIED && $manifest->intervalSeconds < self::DENIED_SECONDS) {
                $changes['next_read_at'] = now()->addSeconds(self::DENIED_SECONDS);
            }
        } catch (InvalidExtension $e) {
            $found = null;
            $changes = ['status' => ExtensionDevice::BLOCKED, 'error' => $e->problems[0]];
        }

        $pending = DB::transaction(function () use ($device, $version, $token, $changes, $found, $manifest): ?bool {
            $current = ExtensionDevice::query()->lockForUpdate()->find($device->id);
            // Whatever was changed, disabled, updated or removed meanwhile: this reading belongs to the time before.
            if ($current === null || ! $current->is_enabled || $current->claimed_until === null || $current->claim !== $token
                || ! Extension::query()->whereKey($current->extension_id)->whereNull('disabled_at')->where('current_version_id', $version?->id)->exists()) {
                return null;
            }
            if ($found !== null && $this->publishers->refusal($current->extension->public_key, $version->digest) !== null) {
                return null; // Revoked while it was read; the next reading says so.
            }
            $previous = $current->health;
            if ($found !== null) {
                // Judged here: limits saved while the device was read count already.
                $problems = DeviceLimits::judge($found->metrics, $current->limits ?? [], $current->limit_problems ?? []);
                $changes += ['limit_problems' => $problems === [] ? null : $problems, 'health' => self::health($found, $problems)];
            }
            $current->forceFill([...$changes, 'claimed_until' => null]);
            DeviceAlerts::record($current, $previous);
            $current->save();
            if ($found !== null) {
                $this->history->record($current, $found->metrics, $changes['read_at'] ?? now(), $manifest->intervalSeconds);
            } elseif ($changes['status'] === ExtensionFailure::UNREACHABLE) {
                $this->history->missed($current, $current->attempted_at ?? now());
            }

            return $current->pending_notices !== null;
        });
        if ($pending) {
            $this->alerts->flush($device->id);
        }

        return $pending !== null;
    }

    /** @param array<string, array{label: string, health: string}> $problems */
    private static function health(Observation $found, array $problems): StorageHealth
    {
        $healths = array_map(fn (array $item): StorageHealth => StorageHealth::from($item['health']), [...$found->components, ...array_values($problems)]);

        return array_any($healths, fn (StorageHealth $health): bool => $health !== StorageHealth::Unknown) ? StorageHealth::worst($healths) : StorageHealth::Unknown;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Domain\Notifications\AdminNotifier;
use App\Enums\NotificationEvent;
use App\Enums\StorageHealth;
use App\Models\ExtensionDevice;
use App\Models\Notice;
use App\Models\NoticeDelivery;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Lasting health and reading problems have independent recoveries (docs/adr/0109 §11). */
final readonly class DeviceAlerts
{
    public function __construct(private AdminNotifier $notifier) {}

    /** Append under the reader's row lock, before the reading is saved. */
    public static function record(ExtensionDevice $device, StorageHealth $previous): void
    {
        $pending = $device->pending_notices ?? [];
        $failures = $device->failed_readings;
        if ($device->status !== ExtensionDevice::OK) {
            $device->failed_readings = min(3, $failures + 1);
            if ($failures === 2) {
                $pending[] = ['kind' => 'reading', 'severity' => 'warning', 'parts' => []];
            }
        } else {
            $device->failed_readings = 0;
            if ($failures === 3) {
                $pending[] = ['kind' => 'reading', 'severity' => null, 'parts' => []];
            }
            // Unknown neither resolves the last known problem nor starts it again.
            $previous = $device->alert_health ?? $previous;
            $device->alert_health = $device->health === StorageHealth::Unknown ? $previous : $device->health;
            if ($device->health->isWorseThan($previous)) {
                $parts = [];
                foreach ([...$device->components ?? [], ...array_values($device->limit_problems ?? [])] as $part) {
                    if (StorageHealth::from($part['health'])->rank() > 0) {
                        $parts[] = $part['label'];
                    }
                }
                $pending[] = ['kind' => 'health', 'severity' => $device->health->value, 'parts' => $parts];
            } elseif ($previous->rank() > 0 && $device->health === StorageHealth::Ok) {
                $pending[] = ['kind' => 'health', 'severity' => null, 'parts' => []];
            }
        }
        $device->pending_notices = $pending === [] ? null : $pending;
    }

    /** A collector may have stopped after committing a reading, even one not due again for a day. */
    public function retry(): void
    {
        try {
            foreach (ExtensionDevice::query()->select('id')->whereNotNull('pending_notices')->lazyById(100) as $device) {
                $this->flush($device->id);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Consume and record the notices atomically. Other collectors see an empty list after commit. */
    public function flush(int $id): void
    {
        try {
            DB::transaction(function () use ($id): void {
                $device = ExtensionDevice::query()->whereNotNull('pending_notices')->lockForUpdate()->find($id);
                if ($device === null || ! DeviceInventory::enabled($device)) {
                    return;
                }
                foreach ($device->pending_notices ?? [] as $transition) {
                    $key = "device:{$id}:{$transition['kind']}";
                    if ($transition['severity'] === null) {
                        $this->notifier->recovered(NotificationEvent::DeviceUnhealthy, $key);
                    } else {
                        $this->notifier->deviceUnhealthy($device, $key, $transition['severity'], $transition['parts'], $transition['kind'] === 'reading');
                    }
                }
                $device->forceFill(['pending_notices' => null])->save();
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Pausing, deleting or disabling is not a recovery to announce. The extension
     * changes its devices in bulk, so close both kinds in bulk too.
     *
     * @param  array<int, int>  $ids
     */
    public static function stop(array $ids): void
    {
        foreach (array_chunk($ids, 400) as $chunk) {
            ExtensionDevice::query()->whereKey($chunk)->toBase()->update([
                'read_requested' => false, 'failed_readings' => 0, 'alert_health' => StorageHealth::Unknown->value, 'pending_notices' => null,
            ]);
            $keys = [];
            foreach ($chunk as $id) {
                $keys[] = "device:{$id}:health";
                $keys[] = "device:{$id}:reading";
            }
            $notices = Notice::query()->where('event', NotificationEvent::DeviceUnhealthy)->whereIn('dedup_key', $keys);
            NoticeDelivery::query()->whereIn('notice_id', (clone $notices)->select('id'))->where('status', 'queued')
                ->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'This device is not read.']);
            $notices->whereNull('resolved_at')->update(['resolved_at' => now()]);
        }
    }
}

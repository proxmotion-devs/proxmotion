<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Access\AccessScope;
use App\Domain\Backups\BackupJobCollector;
use App\Domain\Extensions\DeviceStorages;
use App\Enums\NotificationEvent;
use App\Models\BackupJob;
use App\Models\ExtensionDevice;
use App\Models\NetworkStorage;
use App\Models\Notice;
use App\Models\NoticeDelivery;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Notices one lost network storage explains form an incident (docs/adr/0112):
 * the storage's, those of the device it lies on and those of the backup jobs
 * that write to it. Works without any extension; a device only joins.
 */
final class Incidents
{
    /** Gives a notice the incident of the open notices the same lost storage explains. */
    public static function relate(Notice $notice): void
    {
        $lost = self::behind($notice);
        if ($lost->isEmpty()) {
            return;
        }

        $jobs = BackupJob::query()->where('kind', BackupJob::BACKUP)->whereIn('cluster_id', $lost->pluck('cluster_id'))->whereIn('storage', $lost->pluck('name'))->get()
            ->filter(fn (BackupJob $job): bool => self::explains($lost, $job));
        $devices = DeviceStorages::devicesOf($lost)->flatMap(fn (ExtensionDevice $device): array => ["device:{$device->id}:health", "device:{$device->id}:reading"]);
        $related = Notice::query()->whereNull('resolved_at')->whereKeyNot($notice->id)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('event', NotificationEvent::StorageUnhealthy)->whereIn('dedup_key', $lost->map(fn (NetworkStorage $share): string => "cluster:{$share->cluster_id}")->unique()))
                ->orWhere(fn (Builder $query) => $query->where('event', NotificationEvent::BackupJobUnhealthy)->whereIn('dedup_key', $jobs->map(BackupJobCollector::key(...))))
                ->orWhere(fn (Builder $query) => $query->where('event', NotificationEvent::DeviceUnhealthy)->whereIn('dedup_key', $devices)))
            ->orderBy('id')->get(['id', 'incident']);
        if ($related->isEmpty()) {
            return;
        }

        $known = $related->pluck('incident')->push($notice->incident)->filter()->unique()->values();
        $incident = $known->first() ?? (string) Str::uuid();
        Notice::query()->whereKey([...$related->modelKeys(), $notice->id])->orWhereIn('incident', $known)->update(['incident' => $incident]);
        $notice->setAttribute('incident', $incident)->syncOriginalAttribute('incident');
    }

    /**
     * Whether a recipient was already told that no node reaches the storage this
     * backup job writes to. Null while that is not so, or for other notices.
     *
     * @return (Closure(string, string|null, AccessScope|null): bool)|null
     */
    public static function told(Notice $notice): ?Closure
    {
        $share = $notice->event === NotificationEvent::BackupJobUnhealthy ? self::behind($notice)->first() : null;
        $outage = $share === null ? null : Notice::query()->where('event', NotificationEvent::StorageUnhealthy)
            ->where('dedup_key', "cluster:{$share->cluster_id}")->whereNull('resolved_at')->latest('id')->first();
        if ($share === null || $outage === null) {
            return null;
        }
        $reached = self::reached($outage);

        // The cluster's notice may be about something else by now, or name the storage to others only.
        return fn (string $channel, ?string $recipient, ?AccessScope $scope): bool => isset($reached[self::address($channel, $recipient)])
            && in_array($share->name, array_map(fn (array $line): string|int|null => $line[1]['storage'] ?? null, $outage->alert('new', $scope ?? AccessScope::everything())->lines), true);
    }

    /**
     * @param  bool  $tried  also who it could not be delivered to
     * @return array<string, true> who got this notice, or will
     */
    public static function reached(Notice $notice, bool $tried = false): array
    {
        $reached = [];
        foreach (NoticeDelivery::query()->where('notice_id', $notice->id)->where('kind', '!=', 'recovered')->when(! $tried, fn (Builder $query) => $query->where('status', '!=', 'failed'))->get(['channel', 'recipient']) as $delivery) {
            $reached[self::address($delivery->channel, $delivery->recipient)] = true;
        }

        return $reached;
    }

    public static function address(string $channel, ?string $recipient): string
    {
        return $channel.'|'.Str::lower(trim((string) $recipient));
    }

    /**
     * The latest troubles of a device and what else belonged to them, as far as the user may see it.
     *
     * @return list<array<string, mixed>>
     */
    public static function ofDevice(ExtensionDevice $device, User $user): array
    {
        $notices = Notice::query()->visibleTo($user)->where('event', NotificationEvent::DeviceUnhealthy)
            ->whereIn('dedup_key', ["device:{$device->id}:health", "device:{$device->id}:reading"])->latest('id')->limit(10)->get();
        $related = Notice::query()->visibleTo($user)->whereIn('incident', $notices->pluck('incident')->filter())
            ->where('event', '!=', NotificationEvent::DeviceUnhealthy)->orderBy('id')->limit(100)->get();
        $row = fn (Notice $notice): array => [
            'uuid' => $notice->uuid, 'subject' => $notice->alert()->title(), 'severity' => $notice->severity,
            'first_at' => $notice->first_at?->toIso8601String(), 'resolved_at' => $notice->resolved_at?->toIso8601String(),
        ];

        return array_values($notices->map(fn (Notice $notice): array => [
            ...$row($notice), 'incident' => $notice->incident,
            'related' => $notice->incident === null ? [] : $related->where('incident', $notice->incident)->map($row)->values()->all(),
        ])->all());
    }

    /** @return Collection<int, NetworkStorage> the lost storages that may explain a notice */
    private static function behind(Notice $notice): Collection
    {
        $id = (int) (explode(':', (string) $notice->dedup_key)[1] ?? 0);
        $none = new Collection;
        if ($id === 0) {
            return $none;
        }
        if ($notice->event === NotificationEvent::StorageUnhealthy) {
            return DeviceStorages::lost()->where('cluster_id', $id)->values();
        }
        if ($notice->event === NotificationEvent::BackupJobUnhealthy) {
            $job = BackupJob::query()->find($id);

            return $job?->storage === null ? $none : DeviceStorages::lost()->filter(fn (NetworkStorage $share): bool => self::explains(new Collection([$share]), $job))->values();
        }
        $device = $notice->event === NotificationEvent::DeviceUnhealthy ? ExtensionDevice::query()->find($id) : null;

        return $device === null ? $none : DeviceStorages::lost()->filter(fn (NetworkStorage $share): bool => DeviceStorages::lies($share, $device))->values();
    }

    /**
     * A job fails for its storage only when no node reaches it.
     *
     * @param  Collection<int, NetworkStorage>  $lost
     */
    private static function explains(Collection $lost, BackupJob $job): bool
    {
        return $lost->contains(fn (NetworkStorage $share): bool => $share->cluster_id === $job->cluster_id && $share->name === $job->storage && $share->lost_everywhere);
    }
}

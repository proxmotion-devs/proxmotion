<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Access\AccessScope;
use App\Domain\Audit\AuditSnapshot;
use App\Domain\Settings\PanelSettings;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Jobs\SendChatMessage;
use App\Models\Concerns\RespectsAccessScope;
use App\Models\Notice;
use App\Models\NoticeDelivery;
use App\Models\User;
use App\Notifications\AdminAlert;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Keeps every notification, decides whether it is news, and sends it to the
 * channels that want it (docs/adr/0096).
 */
final class Notices
{
    /**
     * @param  string|null  $key  what the same trouble has in common
     * @param  bool  $throttle  whether a repeat within the throttle window is only counted
     */
    public function raise(AdminAlert $alert, NotificationEvent $event, ?Model $about, Permission $needs, ?Permission $also, ?string $key, bool $throttle, ?string $severity = null): void
    {
        $severity ??= $event->severity();
        $minutes = (int) PanelSettings::get('notification_throttle_minutes');
        $repeat = $key !== null && $throttle && ! Cache::add("notifications:{$event->value}:{$key}", true, now()->addMinutes($minutes));
        $notice = $key === null ? null : Notice::query()->where('event', $event)->where('dedup_key', $key)->latest('id')->first();

        // A lasting state stays one notice until it is over; anything else is a new one after the window.
        if ($notice !== null && ! $repeat && (! $event->lasts() || $notice->resolved_at !== null)) {
            $notice = null;
        }

        if ($notice !== null) {
            $back = $notice->resolved_at !== null;
            $silent = $repeat || ($throttle && $notice->acknowledged_at !== null);
            $notice->forceFill([
                'severity' => ! $back && $notice->severity === 'critical' ? 'critical' : $severity,
                'occurrences' => $notice->occurrences + 1, 'last_at' => now(), 'resolved_at' => null,
                'subject' => $alert->subject, 'replace' => $alert->replace, 'lines' => $alert->lines, 'url' => $alert->url,
                'is_quiet' => $silent && ($back || $notice->is_quiet),
                // Without a throttle only a change for the worse is raised: that is news again.
                'acknowledged_at' => $back || ! $throttle ? null : $notice->acknowledged_at,
            ])->save();

            rescue(fn () => Incidents::relate($notice));

            if (! $silent) {
                $this->deliver($notice, 'new');
            }

            return;
        }

        if ($repeat) {
            return;
        }

        $place = AuditSnapshot::subject($about);
        $notice = new Notice;
        $notice->forceFill([
            'event' => $event, 'severity' => $severity,
            'subject' => $alert->subject, 'replace' => $alert->replace, 'lines' => $alert->lines, 'url' => $alert->url,
            'permission' => $needs->value, 'also_permission' => $also?->value,
            'is_scoped' => $about !== null && in_array(RespectsAccessScope::class, class_uses_recursive($about), true),
            'location_id' => $place['location_id'], 'cluster_id' => $place['cluster_id'], 'node_id' => $place['node_id'],
            'dedup_key' => $key, 'occurrences' => 1, 'first_at' => now(), 'last_at' => now(),
        ])->save();
        rescue(fn () => Incidents::relate($notice));

        $this->deliver($notice, 'new');
    }

    /** A lasting state is over: said once to the channels, unless nobody had been told of it. */
    public function recovered(NotificationEvent $event, ?string $key = null): void
    {
        $notices = Notice::query()->where('event', $event)->whereNull('resolved_at')
            ->when($key !== null, fn ($query) => $query->where('dedup_key', $key))->get();

        foreach ($notices as $notice) {
            $notice->forceFill(['resolved_at' => now()])->save();

            if ($event->tellsRecovery() && ! $notice->is_quiet) {
                $this->deliver($notice, 'recovered');
            }
        }
    }

    /** Say again what still lasts and nobody has acknowledged. */
    public function remind(): int
    {
        $hours = (int) PanelSettings::get('notification_reminder_hours');

        if ($hours === 0) {
            return 0;
        }

        $due = Notice::query()->open()
            ->where('event', '!=', NotificationEvent::DeviceUnhealthy)
            ->whereIn('event', array_values(array_filter(NotificationEvent::cases(), fn (NotificationEvent $event): bool => $event->lasts() && $event->tellsRecovery())))
            ->whereRaw('coalesce(sent_at, first_at) <= ?', [now()->subHours($hours)])
            ->get();

        foreach ($due as $notice) {
            $notice->forceFill(['is_quiet' => false])->save();
            $this->deliver($notice, 'reminder');
        }

        return $due->count();
    }

    /**
     * The storage is back but the backup job behind it still has its trouble,
     * or the message about the storage never arrived: now those spared the
     * message hear of it (docs/adr/0112).
     */
    public function release(): int
    {
        $released = 0;
        foreach (Notice::query()->open()->where('is_held', true)->get() as $notice) {
            $released += $this->deliver($notice, 'new', untold: true) ? 1 : 0;
        }

        return $released;
    }

    /** @param  bool  $untold  only to those who have not heard of it yet */
    private function deliver(Notice $notice, string $kind, bool $untold = false): bool
    {
        // Whoever knows that the storage is out of reach need not hear of every backup job on it.
        $told = $kind === 'recovered' ? null : rescue(fn () => Incidents::told($notice));
        $reached = $untold || ($kind === 'recovered' && $notice->is_held) ? Incidents::reached($notice, tried: $untold) : null;
        $held = $sent = false;
        $spare = function (string $channel, ?string $recipient, ?AccessScope $scope) use ($told, $reached, $kind, &$held, &$sent): bool {
            if ($reached !== null && isset($reached[Incidents::address($channel, $recipient)]) === ($kind !== 'recovered')) {
                return true;
            }
            if ($told !== null && $told($channel, $recipient, $scope)) {
                $held = true;

                return true;
            }
            $sent = true;

            return false;
        };
        if (! $untold) {
            $notice->forceFill(['sent_at' => now()])->save();
        }
        $this->send($notice, $kind, $spare);
        if ($untold && $sent) {
            $notice->forceFill(['sent_at' => now()])->save();
        }

        if ($kind !== 'recovered' && (bool) $notice->is_held !== $held) {
            $notice->forceFill(['is_held' => $held])->save();
        }

        return $sent;
    }

    /** @param  Closure(string, string|null, AccessScope|null): bool  $spare */
    private function send(Notice $notice, string $kind, Closure $spare): void
    {
        foreach (Chats::wanting($notice->event) as $chat) {
            if ($spare($chat, null, null)) {
                continue;
            }
            $delivery = $this->record($notice, $kind, $chat);
            $alert = $notice->alert($kind);
            if ($notice->event === NotificationEvent::DeviceUnhealthy) {
                $alert->delivery = $delivery;
                SendChatMessage::dispatch($chat, $alert, null, $delivery)->beforeCommit();
            } else {
                SendChatMessage::dispatch($chat, $alert, null, $delivery)->afterCommit();
            }
        }

        if (! PanelSettings::get('notifications_enabled')) {
            return;
        }

        $admins = User::query()->whereNotNull('email_verified_at')->whereNull('disabled_at')->with('role')->get()
            ->filter(fn (User $user): bool => $user->wantsNotification($notice->event)
                && Notice::query()->whereKey($notice->id)->visibleTo($user)->exists());

        foreach ($admins as $admin) {
            $scope = AccessScope::for($admin);
            if ($notice->event === NotificationEvent::StorageUnhealthy && ! $scope->unrestricted && count($notice->alert('new', $scope)->lines) === 1) {
                // Only the cluster introduction remains. None of the affected nodes is in scope.
                continue;
            }
            if (! $spare('mail', $admin->email, $scope)) {
                $admin->notify($this->mail($notice, $kind, $admin->email, $scope, $admin));
            }
        }

        // Not twice to an administrator who already got it.
        $sent = $admins->map(fn (User $user): string => Str::lower(trim($user->email)))->all();
        /** @var list<string> $recipients */
        $recipients = PanelSettings::get('notification_recipients');

        foreach ($recipients as $address) {
            if (! in_array(Str::lower(trim($address)), $sent, true) && ! $spare('mail', $address, null)) {
                Notification::route('mail', $address)->notify($this->mail($notice, $kind, $address));
            }
        }
    }

    private function mail(Notice $notice, string $kind, string $address, ?AccessScope $scope = null, ?User $viewer = null): AdminAlert
    {
        $alert = $notice->alert($kind, $scope, $viewer);
        $alert->delivery = $this->record($notice, $kind, 'mail', $address);
        if ($notice->event === NotificationEvent::DeviceUnhealthy) {
            $alert->beforeCommit();
        }

        return $alert;
    }

    private function record(Notice $notice, string $kind, string $channel, ?string $recipient = null): int
    {
        $delivery = new NoticeDelivery;
        $delivery->forceFill(['notice_id' => $notice->id, 'kind' => $kind, 'channel' => $channel, 'recipient' => $recipient, 'status' => 'queued', 'queued_at' => now()])->save();

        return $delivery->id;
    }
}

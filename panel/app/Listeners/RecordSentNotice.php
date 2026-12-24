<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\NoticeDelivery;
use App\Notifications\AdminAlert;
use Illuminate\Notifications\Events\NotificationSent;

/** The mail server took a notification (docs/adr/0096 §5). */
final class RecordSentNotice
{
    public function handle(NotificationSent $event): void
    {
        if ($event->notification instanceof AdminAlert) {
            NoticeDelivery::finish($event->notification->delivery);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One message about a notice on one channel (docs/adr/0096 §5).
 *
 * @property int $id
 * @property int $notice_id
 * @property string $kind new, reminder or recovered
 * @property string $channel mail, telegram, discord or webhook
 * @property string|null $recipient the mail address
 * @property string $status queued, sent or failed
 * @property string|null $error
 * @property Carbon|null $queued_at
 * @property Carbon|null $finished_at
 */
class NoticeDelivery extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['queued_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /** How a message ended; nothing for messages without a record (tests, the activity log). */
    public static function finish(?int $id, ?string $error = null): void
    {
        if ($id !== null) {
            self::query()->whereKey($id)->update([
                'status' => $error === null ? 'sent' : 'failed',
                'error' => $error === null ? null : Str::limit($error, 290),
                'finished_at' => now(),
            ]);
        }
    }
}

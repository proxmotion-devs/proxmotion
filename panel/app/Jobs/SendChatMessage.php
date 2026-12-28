<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Errors\OperationErrors;
use App\Domain\Notifications\ChatNotSent;
use App\Domain\Notifications\Chats;
use App\Models\NoticeDelivery;
use App\Notifications\AdminAlert;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends one notification, or a part of the activity log, to Telegram,
 * Discord or the webhook (docs/adr/0082, 0096). The connection is read when it runs: a token
 * never waits in the queue.
 */
final class SendChatMessage implements ShouldQueue
{
    use Queueable;

    /** The row that says how it ended; with a default, for messages queued by an older release. */
    public ?int $delivery = null;

    /** Failures; being told to wait is none, so many messages at once all arrive. */
    public int $maxExceptions = 5;

    public int $timeout = 30;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public readonly string $chat, public readonly AdminAlert|string $message, public readonly ?string $url = null, ?int $delivery = null)
    {
        $this->delivery = $delivery;
    }

    public function handle(Chats $chats, OperationErrors $errors): void
    {
        try {
            if ($this->message instanceof AdminAlert) {
                if (! $this->message->deliverable()) {
                    return;
                }
                $chats->sendAlert($this->chat, $this->message);
            } else {
                $chats->sendText($this->chat, $this->message, $this->url);
            }
        } catch (ChatNotSent $e) {
            if ($e->retryAfter !== null) {
                $this->release($e->retryAfter);

                return;
            }

            throw $e;
        }

        NoticeDelivery::finish($this->delivery);
        $errors->chatDelivered($this->chat);
    }

    /** Older news is worth no more messages. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(2);
    }

    public function failed(?Throwable $e): void
    {
        $reason = $e instanceof ChatNotSent ? $e->getMessage() : 'Not sent within two hours.';
        NoticeDelivery::finish($this->delivery, $reason);
        app(OperationErrors::class)->chatFailed($this->chat, $reason, $e);
    }
}

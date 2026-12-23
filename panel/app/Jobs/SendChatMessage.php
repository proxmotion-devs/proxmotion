<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Errors\OperationErrors;
use App\Domain\Notifications\ChatNotSent;
use App\Domain\Notifications\Chats;
use App\Notifications\AdminAlert;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends one notification, or a part of the activity log, to Telegram or
 * Discord (docs/adr/0082). The connection is read when it runs: a token
 * never waits in the queue.
 */
final class SendChatMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public readonly string $chat, public readonly AdminAlert|string $message, public readonly ?string $url = null) {}

    public function handle(Chats $chats, OperationErrors $errors): void
    {
        try {
            if ($this->message instanceof AdminAlert) {
                $chats->sendAlert($this->chat, $this->message);
            } else {
                $chats->sendText($this->chat, $this->message, $this->url);
            }
        } catch (ChatNotSent $e) {
            if ($e->retryAfter !== null && $this->attempts() < $this->tries) {
                $this->release($e->retryAfter);

                return;
            }

            throw $e;
        }

        $errors->chatDelivered($this->chat);
    }

    public function failed(?Throwable $e): void
    {
        app(OperationErrors::class)->chatFailed($this->chat, $e instanceof ChatNotSent ? $e->getMessage() : 'The job failed.', $e);
    }
}

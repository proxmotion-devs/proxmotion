<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use RuntimeException;

/**
 * Telegram or Discord did not take a message (docs/adr/0082). Its message
 * never holds the address that was called: the bot token and the webhook's
 * secret are part of it.
 */
final class ChatNotSent extends RuntimeException
{
    /** @param  int|null  $retryAfter  seconds the service asks to wait */
    public function __construct(string $message, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }
}

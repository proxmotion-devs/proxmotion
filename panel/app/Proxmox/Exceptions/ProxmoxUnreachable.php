<?php

declare(strict_types=1);

namespace App\Proxmox\Exceptions;

class ProxmoxUnreachable extends ProxmoxException
{
    /** A write may have reached Proxmox before the connection failed (never retried elsewhere). */
    public bool $maybeSent = false;

    public static function afterSending(string $host, string $reason): self
    {
        $exception = self::allHostsFailed([$host], $reason.' (the request may have been received)');
        $exception->maybeSent = true;

        return $exception;
    }

    /**
     * @param  list<string>  $hosts
     */
    public static function allHostsFailed(array $hosts, string $reason): self
    {
        return new self(sprintf('Could not reach Proxmox at %s: %s', implode(', ', $hosts), $reason));
    }
}

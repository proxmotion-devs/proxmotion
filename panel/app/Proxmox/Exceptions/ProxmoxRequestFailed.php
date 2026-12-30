<?php

declare(strict_types=1);

namespace App\Proxmox\Exceptions;

class ProxmoxRequestFailed extends ProxmoxException
{
    public function __construct(
        string $message,
        public readonly int $status,
    ) {
        parent::__construct($message, $status);
    }

    /**
     * The host answered that it did not reach the node, or not in time (pveproxy's 596-599).
     * It says nothing about the node's tasks. Only reads end so: a write is ProxmoxUnreachable.
     */
    public function notForwarded(): bool
    {
        return $this->status >= 596 && $this->status <= 599;
    }
}

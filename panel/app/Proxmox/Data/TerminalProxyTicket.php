<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

use SensitiveParameter;

final readonly class TerminalProxyTicket
{
    public function __construct(
        public int $port,
        #[SensitiveParameter] public string $ticket,
        public string $user,
    ) {}

    /** @param array<mixed> $data */
    public static function fromApi(#[SensitiveParameter] array $data): self
    {
        return new self(...ProxyTicketFields::parse($data, terminal: true));
    }

    /** @return array{port: int, ticket: string, user: string} */
    public function __debugInfo(): array
    {
        return ['port' => $this->port, 'ticket' => '********', 'user' => $this->user];
    }
}

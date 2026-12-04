<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

use SensitiveParameter;
use UnexpectedValueException;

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
        $port = filter_var($data['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $ticket = $data['ticket'] ?? null;
        $user = $data['user'] ?? null;

        if ($port === false || ! is_string($ticket) || $ticket === '' || strpbrk($ticket, "\r\n") !== false
            || ! is_string($user) || $user === '' || strpbrk($user, ":\r\n") !== false) {
            throw new UnexpectedValueException('Proxmox returned an incomplete termproxy answer.');
        }

        return new self($port, $ticket, $user);
    }

    /** @return array{port: int, ticket: string, user: string} */
    public function __debugInfo(): array
    {
        return ['port' => $this->port, 'ticket' => '********', 'user' => $this->user];
    }
}

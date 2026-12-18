<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

use SensitiveParameter;
use UnexpectedValueException;

/**
 * The answer of POST /nodes/{node}/qemu/{vmid}/vncproxy: a VNC listener on the
 * node that waits briefly for a vncwebsocket connection.
 */
final readonly class VncProxyTicket
{
    public function __construct(
        public int $port,
        #[SensitiveParameter] public string $ticket,
        #[SensitiveParameter] public string $password,
    ) {}

    /**
     * @param  array<mixed>  $data
     */
    public static function fromApi(#[SensitiveParameter] array $data): self
    {
        $port = filter_var($data['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $ticket = $data['ticket'] ?? null;
        $password = $data['password'] ?? null;

        // The ticket goes into the vncwebsocket URL and the console proxy's request: no line breaks.
        if ($port === false || ! is_string($ticket) || $ticket === '' || strpbrk($ticket, "\r\n") !== false
            || ! is_string($password) || $password === '' || strpbrk($password, "\r\n") !== false) {
            throw new UnexpectedValueException('Proxmox returned an incomplete vncproxy answer.');
        }

        return new self($port, $ticket, $password);
    }

    /**
     * Keep the ticket and password out of dumps and logs.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['port' => $this->port, 'ticket' => '********', 'password' => '********'];
    }
}

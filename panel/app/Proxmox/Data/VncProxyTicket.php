<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

use SensitiveParameter;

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
        return new self(...ProxyTicketFields::parse($data, terminal: false));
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

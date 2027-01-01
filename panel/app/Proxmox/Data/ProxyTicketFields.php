<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

use SensitiveParameter;
use UnexpectedValueException;

/** Validate the fields before they reach a WebSocket request or the terminal handshake. */
final class ProxyTicketFields
{
    /**
     * @param  array<mixed>  $data
     * @return array{int, string, string}
     */
    public static function parse(#[SensitiveParameter] array $data, bool $terminal): array
    {
        $port = filter_var($data['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $ticket = $data['ticket'] ?? null;
        $credential = $data[$terminal ? 'user' : 'password'] ?? null;

        if ($port === false || ! is_string($ticket) || $ticket === '' || strpbrk($ticket, "\r\n") !== false
            || ! is_string($credential) || $credential === '' || strpbrk($credential, $terminal ? ":\r\n" : "\r\n") !== false) {
            throw new UnexpectedValueException($terminal
                ? 'Proxmox returned an incomplete termproxy answer.'
                : 'Proxmox returned an incomplete vncproxy answer.');
        }

        return [$port, $ticket, $credential];
    }
}

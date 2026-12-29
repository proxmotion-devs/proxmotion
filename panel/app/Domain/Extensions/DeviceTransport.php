<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use Illuminate\Http\Client\ConnectionException;

/** Sends a request the manifest allows to the device. */
interface DeviceTransport
{
    /**
     * @param  array<string, string>  $headers
     * @param  int  $seconds  how long to wait for the answer
     * @return array{status: int, headers: array<string, string>, body: string}
     *
     * @throws ConnectionException
     * @throws RequestRefused
     */
    public function send(string $method, string $target, array $headers, string $body, int $seconds = 20): array;
}

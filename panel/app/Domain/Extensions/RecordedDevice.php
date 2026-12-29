<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use Illuminate\Http\Client\ConnectionException;

/**
 * A device played back from a file, for authors and tests:
 * {"GET /path": {"status": 200, "headers": {}, "json": …}}.
 */
final class RecordedDevice implements DeviceTransport
{
    /** @var list<string> */
    public array $sent = [];

    /** @param array<string, array{status?: int, headers?: array<string, string>, json?: mixed, body?: string}|null> $answers null = no answer */
    public function __construct(private readonly array $answers) {}

    public function send(string $method, string $target, array $headers, string $body, int $seconds = 20): array
    {
        $this->sent[] = $key = "{$method} {$target}";
        if (array_key_exists($key, $this->answers) && $this->answers[$key] === null) {
            throw new ConnectionException('The device did not answer.');
        }
        $answer = $this->answers[$key] ?? ['status' => 404];

        return [
            'status' => $answer['status'] ?? 200, 'headers' => array_change_key_case($answer['headers'] ?? []),
            'body' => $answer['body'] ?? (array_key_exists('json', $answer) ? json_encode($answer['json'], JSON_THROW_ON_ERROR) : ''),
        ];
    }
}

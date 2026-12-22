<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use Illuminate\Support\Str;
use RuntimeException;

class AgentClient
{
    /** The host agent, or the updater container of a Compose install, has opened its socket. */
    public function present(): bool
    {
        return file_exists(config()->string('proxmotion.agent_socket'));
    }

    /** @param array<string, string> $parameters
     * @return array<string, mixed>
     */
    public function request(string $action, array $parameters = [], ?string $requestId = null): array
    {
        $path = config()->string('proxmotion.agent_socket');
        if (! $this->present()) {
            throw new RuntimeException('Host agent unavailable.');
        }
        $socket = @stream_socket_client('unix://'.$path, $errno, $error, 2);
        if ($socket === false) {
            throw new RuntimeException('Host agent unavailable.');
        }
        try {
            stream_set_timeout($socket, 310);
            // The host's own clock, never the corrected now() (docs/adr/0077): the agent judges the
            // expiry by it, and refused every request of a host running behind internet time.
            $payload = json_encode(['protocol' => 1, 'request' => $requestId ?? (string) Str::uuid(), 'expires' => time() + 300, 'action' => $action, 'parameters' => (object) $parameters], JSON_THROW_ON_ERROR)."\n";
            if (fwrite($socket, $payload) !== strlen($payload)) {
                throw new RuntimeException('Host agent unavailable.');
            }
            $line = fgets($socket, 262144);
            $response = is_string($line) ? json_decode($line, true, flags: JSON_THROW_ON_ERROR) : null;
            if (! is_array($response) || ($response['protocol'] ?? null) !== 1 || ($response['ok'] ?? false) !== true || ! is_array($response['result'] ?? null)) {
                throw new RuntimeException('Host agent refused the request.');
            }

            return $response['result'];
        } finally {
            fclose($socket);
        }
    }

    /** @return array<string, mixed> */
    public function plan(?string $target): array
    {
        if ($target === null || ReleaseCatalog::channel($target) === null) {
            return ['status' => 'unavailable'];
        }
        try {
            return $this->request('upgrade.plan', ['version' => $target]);
        } catch (\Throwable) {
            return ['status' => 'unavailable'];
        }
    }
}

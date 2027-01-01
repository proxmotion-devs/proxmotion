<?php

declare(strict_types=1);

namespace App\Domain\Networking\ReverseDns;

use App\Support\Network\OutboundTarget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;

final readonly class CloudflareDnsDriver implements ReverseDnsDriver
{
    public const URL = 'https://api.cloudflare.com/client/v4';

    public function __construct(
        private HttpFactory $http,
        private OutboundTarget $outbound,
        #[\SensitiveParameter] private string $token,
        private int $ttl = 300,
    ) {}

    public function publishes(): bool
    {
        return true;
    }

    public function set(string $zone, string $ptrName, string $hostname): void
    {
        $name = $this->name($ptrName);
        $path = $this->records($zone, $name);
        $records = $this->lookup($path, $name);
        $body = ['type' => 'PTR', 'name' => $name, 'content' => $this->name($hostname), 'ttl' => $this->ttl];
        if ($records === []) {
            $this->send('POST', $path, $body);

            return;
        }

        // Keep one record, matching the existing replace semantics of PowerDNS.
        $this->send('PUT', $path.'/'.$records[0], $body);
        foreach (array_slice($records, 1) as $id) {
            $this->send('DELETE', $path.'/'.$id);
        }
    }

    public function remove(string $zone, string $ptrName): void
    {
        $name = $this->name($ptrName);
        $path = $this->records($zone, $name);
        foreach ($this->lookup($path, $name) as $id) {
            $this->send('DELETE', $path.'/'.$id);
        }
    }

    public function test(): void
    {
        $result = $this->send('GET', '/user/tokens/verify');
        if (($result['status'] ?? null) !== 'active') {
            throw new ReverseDnsFailed('The Cloudflare token is not active.');
        }
    }

    private function name(string $name): string
    {
        $name = strtolower(rtrim($name, '.'));
        if (strlen($name) > 253 || ! preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $name)) {
            throw new ReverseDnsFailed('Invalid DNS name.');
        }

        return $name;
    }

    private function records(string $zone, string $name): string
    {
        $zone = $this->name($zone);
        if ((! str_ends_with($zone, '.in-addr.arpa') && ! str_ends_with($zone, '.ip6.arpa')) || ($name !== $zone && ! str_ends_with($name, '.'.$zone))) {
            throw new ReverseDnsFailed('The PTR name is outside the reverse zone.');
        }

        $id = Cache::remember('cloudflare-zone:'.hash_hmac('sha256', $zone, $this->token), 300, function () use ($zone): string {
            $rows = $this->send('GET', '/zones', ['name' => $zone, 'per_page' => 50]);
            foreach ($rows as $row) {
                if (is_array($row) && ($row['name'] ?? null) === $zone) {
                    return $this->id($row['id'] ?? null);
                }
            }
            throw new ReverseDnsFailed('The Cloudflare reverse zone was not found.');
        });

        return '/zones/'.$this->id($id).'/dns_records';
    }

    /** @return list<string> */
    private function lookup(string $path, string $name): array
    {
        $rows = $this->send('GET', $path, ['type' => 'PTR', 'name' => $name, 'per_page' => 100]);
        $ids = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ($row['type'] ?? null) !== 'PTR' || ($row['name'] ?? null) !== $name) {
                throw new ReverseDnsFailed('Cloudflare returned an unexpected DNS record.');
            }
            $ids[] = $this->id($row['id'] ?? null);
        }

        return $ids;
    }

    private function id(mixed $id): string
    {
        if (! is_string($id) || ! preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new ReverseDnsFailed('Cloudflare returned an invalid identifier.');
        }

        return $id;
    }

    /** @param array<string,mixed> $data
     * @return array<array-key,mixed>
     */
    private function send(string $method, string $path, array $data = []): array
    {
        $target = $this->outbound->connectTo(self::URL);
        if ($target === null) {
            throw new ReverseDnsFailed('The Cloudflare API address is not allowed.');
        }

        try {
            $response = $this->http->withToken($this->token)->acceptJson()->asJson()
                ->connectTimeout(5)->timeout(15)->withoutRedirecting()
                ->withOptions(['proxy' => '', 'curl' => [CURLOPT_CONNECT_TO => [$target]]])
                ->send($method, self::URL.$path, $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException) {
            throw new ReverseDnsFailed('The Cloudflare API could not be reached.');
        }

        if (! $response->successful() || $response->json('success') !== true) {
            throw new ReverseDnsFailed($response->status() === 429 ? 'Cloudflare API rate limit reached.' : "Cloudflare API request failed (HTTP {$response->status()}).");
        }
        if ($response->json('result_info.total_pages', 1) > 1) {
            throw new ReverseDnsFailed('Cloudflare returned too many DNS records.');
        }
        $result = $response->json('result');
        if (! is_array($result)) {
            throw new ReverseDnsFailed('Cloudflare returned an invalid result.');
        }

        return $result;
    }
}

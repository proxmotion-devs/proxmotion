<?php

declare(strict_types=1);

namespace App\Domain\Networking\ReverseDns;

use App\Support\Network\OutboundTarget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * PowerDNS Authoritative HTTP API (/api/v1, X-API-Key). PTRs are replaced or
 * deleted as one rrset each in the pool's reverse zone, which must already
 * exist on the server. Verified against PowerDNS Authoritative 4.9 (2026-12-08).
 *
 * The API address is checked like a webhook receiver's (OutboundTarget): the
 * API key never goes to loopback, link-local, metadata, NAT64 or multicast
 * addresses, the connection is pinned to the address that was checked, and no
 * proxy from the environment is used. Private LAN addresses stay allowed.
 */
final readonly class PowerDnsDriver implements ReverseDnsDriver
{
    public const TTL = 3600;

    public function __construct(
        private HttpFactory $http,
        private OutboundTarget $outbound,
        private string $apiUrl,
        private string $serverId,
        #[\SensitiveParameter] private string $apiKey,
    ) {}

    /** Validate the configured base URL without performing DNS I/O. */
    public static function validApiUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if ($parts === false || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true) || ! isset($parts['host'])
            || array_intersect_key($parts, array_flip(['user', 'pass', 'query', 'fragment'])) !== []
            || (isset($parts['port']) && $parts['port'] < 1)) {
            return false;
        }
        $host = strtolower(rtrim(trim($parts['host'], '[]'), '.'));

        return $host !== '' && $host !== 'localhost' && ! str_ends_with($host, '.localhost')
            && (filter_var($host, FILTER_VALIDATE_IP) === false || ! OutboundTarget::isForbiddenIp($host));
    }

    public function publishes(): bool
    {
        return true;
    }

    public function set(string $zone, string $ptrName, string $hostname): void
    {
        $this->patch($zone, [
            'name' => "{$ptrName}.",
            'type' => 'PTR',
            'ttl' => self::TTL,
            'changetype' => 'REPLACE',
            'records' => [['content' => rtrim($hostname, '.').'.', 'disabled' => false]],
        ]);
    }

    public function remove(string $zone, string $ptrName): void
    {
        $this->patch($zone, ['name' => "{$ptrName}.", 'type' => 'PTR', 'changetype' => 'DELETE']);
    }

    public function test(): void
    {
        $this->send(fn (PendingRequest $request) => $request->get($this->serverPath()));
    }

    /**
     * @param  array<string, mixed>  $rrset
     */
    private function patch(string $zone, array $rrset): void
    {
        $this->send(fn (PendingRequest $request) => $request->patch(
            $this->serverPath().'/zones/'.rawurlencode(rtrim($zone, '.').'.'),
            ['rrsets' => [$rrset]],
        ));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): void
    {
        $target = self::validApiUrl($this->apiUrl) ? $this->outbound->connectTo(rtrim($this->apiUrl, '/')) : null;

        if ($target === null) {
            throw new ReverseDnsFailed('The PowerDNS API address is not allowed.');
        }

        $request = $this->http
            ->baseUrl(rtrim($this->apiUrl, '/'))
            ->withHeaders(['X-API-Key' => $this->apiKey])
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15)
            // The API key goes only to the address administrators entered, never to one a redirect names.
            ->withoutRedirecting()
            ->withOptions(['proxy' => '', 'curl' => [CURLOPT_CONNECT_TO => [$target]]]);

        try {
            $response = $call($request);
        } catch (ConnectionException) {
            throw new ReverseDnsFailed('The PowerDNS API could not be reached.');
        }

        // A redirect is no success either: it is not followed.
        if (! $response->successful()) {
            // Do not reflect an untrusted endpoint's response or an echoed API key.
            throw new ReverseDnsFailed("PowerDNS answered HTTP {$response->status()}");
        }
    }

    private function serverPath(): string
    {
        return '/api/v1/servers/'.rawurlencode($this->serverId);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * One budget across the installed list, OSV details and candidate releases.
 *
 * @phpstan-import-type Package from Components
 */
class ComponentFeed
{
    private const LIMIT = 524288;

    private float $end;

    /** @var array<string,string> */
    private array $addresses = [];

    public function __construct(float $seconds = 20)
    {
        $this->end = hrtime(true) / 1e9 + $seconds;
    }

    /** @param array<string,mixed>|null $body */
    public function osv(string $path, ?array $body = null): object
    {
        return $this->json($this->request('https://api.osv.dev/v1/'.$path, $body));
    }

    public function nvd(string $keyword, string $from, string $to, int $offset, int $count): object
    {
        $query = http_build_query(['keywordSearch' => $keyword, 'pubStartDate' => $from, 'pubEndDate' => $to, 'resultsPerPage' => $count, 'startIndex' => $offset], '', '&', PHP_QUERY_RFC3986);
        $response = $this->request('https://services.nvd.nist.gov/rest/json/cves/2.0?'.$query, null, 2097152, 10);
        if (! $response->ok() || strlen($response->body()) > 2097152) {
            throw new RuntimeException;
        }

        return json_decode($response->body(), false, 32, JSON_THROW_ON_ERROR);
    }

    /** What endoflife.date knows of a product: only its name is sent (docs/adr/0095). */
    public function lifecycle(string $product): object
    {
        return $this->json($this->request("https://endoflife.date/api/v1/products/{$product}"));
    }

    /**
     * Proxmotion's own published advisories.
     *
     * @return list<mixed>
     */
    public function ownAdvisories(): array
    {
        $response = $this->request('https://api.github.com/repos/proxmotion-devs/proxmotion/security-advisories?state=published&per_page=50');
        $rows = $response->ok() && strlen($response->body()) <= self::LIMIT ? json_decode($response->body(), false, 24, JSON_THROW_ON_ERROR) : null;

        return is_array($rows) ? array_values($rows) : throw new RuntimeException;
    }

    /** @return list<Package> */
    public function release(string $version): array
    {
        if (strlen($version) > 64 || ReleaseCatalog::channel($version) === null) {
            throw new RuntimeException;
        }

        return Cache::remember('components:release:'.$version, 3600, function () use ($version): array {
            $response = $this->download("https://github.com/proxmotion-devs/proxmotion/releases/download/v{$version}/components.json");

            return $response === null ? [] : Components::manifest($this->json($response), $version);
        });
    }

    /** A file of a GitHub release, or null when there is none. */
    public function asset(string $url, int $limit, float $seconds = 5): ?string
    {
        $response = $this->download($url, $limit, $seconds);
        if ($response !== null && (! $response->ok() || strlen($response->body()) > $limit)) {
            throw new RuntimeException;
        }

        return $response?->body();
    }

    private function download(string $url, int $limit = self::LIMIT, float $seconds = 5): ?Response
    {
        $response = $this->request($url, limit: $limit, seconds: $seconds);
        // GitHub serves assets from a signed CDN URL. Never follow another hop.
        if ($response->status() === 302) {
            $url = $response->header('Location');
            if (strlen($url) > 4096 || ! preg_match('~\Ahttps://release-assets\.githubusercontent\.com/[^[:space:][:cntrl:]]+\z~D', $url)) {
                throw new RuntimeException;
            }

            return $this->request($url, limit: $limit, seconds: $seconds);
        }

        return $response->notFound() ? null : $response;
    }

    private function remaining(): float
    {
        $seconds = $this->end - hrtime(true) / 1e9;
        if ($seconds < 0.01) {
            throw new RuntimeException;
        }

        return $seconds;
    }

    /** Resolve once, with the same deadline as the HTTP requests. */
    protected function resolve(string $host): string
    {
        $seconds = (int) $this->remaining();
        if ($seconds < 1) {
            throw new RuntimeException;
        }
        $answer = Process::timeout(min(2, $seconds))->run(['getent', 'ahostsv4', '--', $host])->throw()->output();
        $address = strtok($answer, " \t\n");
        if (! is_string($address) || filter_var($address, FILTER_VALIDATE_IP, ['flags' => FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE]) !== $address || $address === '168.63.129.16') {
            throw new RuntimeException;
        }

        return (string) $address;
    }

    /** @param array<string,mixed>|null $body */
    private function request(string $url, ?array $body = null, int $limit = self::LIMIT, float $seconds = 5): Response
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $this->addresses[$host] ??= $this->resolve($host);
        $timeout = min($seconds, $this->remaining());
        $http = Http::withoutRedirecting()->withOptions([
            'proxy' => '', 'decode_content' => false, 'timeout' => $timeout, 'connect_timeout' => min(2, $timeout),
            // Guzzle refuses CURLOPT_MAXFILESIZE here: progress limits the size.
            'curl' => [CURLOPT_RESOLVE => ["{$host}:443:".$this->addresses[$host]]],
            'progress' => function (float $total, float $downloaded) use ($limit): void {
                if (max($total, $downloaded) > $limit) {
                    throw new RuntimeException;
                }
            },
        ]);
        $response = $body === null ? $http->get($url) : $http->post($url, $body);
        $this->remaining();

        return $response;
    }

    private function json(Response $response): object
    {
        if (! $response->ok() || strlen($response->body()) > self::LIMIT) {
            throw new RuntimeException;
        }

        return json_decode($response->body(), false, 24, JSON_THROW_ON_ERROR);
    }
}

<?php

declare(strict_types=1);

namespace App\Proxmox;

use App\Proxmox\Exceptions\ProxmoxAuthenticationFailed;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\Exceptions\ProxmoxTlsVerificationFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use App\Proxmox\Resources\AccessResource;
use App\Proxmox\Resources\ClusterResource;
use App\Proxmox\Resources\GuestAgentResource;
use App\Proxmox\Resources\LxcResource;
use App\Proxmox\Resources\NodesResource;
use App\Proxmox\Resources\PoolsResource;
use App\Proxmox\Resources\QemuResource;
use App\Proxmox\Resources\TasksResource;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Thin client for the Proxmox VE API. app/Proxmox is the only place in the
 * application that talks to Proxmox.
 */
class ProxmoxClient
{
    /**
     * One curl handler for the whole process, so connections to Proxmox are
     * kept open and reused (keep-alive) instead of a new TCP and TLS
     * handshake per request. Polling loops send a request every few seconds;
     * opening that many new connections can trip connection-rate limits in
     * front of a node (seen on a hosted test node, 2026-10-16).
     */
    private static ?CurlHandler $handler = null;

    /** Connection attempts per host before the next host is tried. */
    private const CONNECT_ATTEMPTS = 2;

    /** Seconds a read about a node waits after that node answered none of the hosts in time. */
    private const SLOW_NODE_TIMEOUT = 5;

    /** @var array<string, true> nodes that did not answer in time, until one of their answers arrives */
    private array $slowNodes = [];

    public function __construct(
        private readonly ProxmoxConnection $connection,
        private readonly HttpFactory $http,
    ) {}

    public function cluster(): ClusterResource
    {
        return new ClusterResource($this, $this->connection->resourcePool);
    }

    public function nodes(): NodesResource
    {
        return new NodesResource($this);
    }

    public function tasks(): TasksResource
    {
        return new TasksResource($this);
    }

    public function qemu(string $node): QemuResource
    {
        return new QemuResource($this, $node);
    }

    public function guestAgent(string $node): GuestAgentResource
    {
        return new GuestAgentResource($this, $node);
    }

    public function lxc(string $node): LxcResource
    {
        return new LxcResource($this, $node);
    }

    public function access(): AccessResource
    {
        return new AccessResource($this);
    }

    public function pools(): PoolsResource
    {
        return new PoolsResource($this);
    }

    public function taskWaiter(): TaskWaiter
    {
        return new TaskWaiter($this);
    }

    /**
     * The Proxmox VE version, e.g. "8.4.1".
     */
    public function version(): string
    {
        $data = $this->get('/version');

        return is_array($data) && is_scalar($data['version'] ?? null) ? (string) $data['version'] : '';
    }

    /**
     * @param  array<string, scalar>  $query
     */
    public function get(string $path, array $query = []): mixed
    {
        return $this->request('GET', $path, $query);
    }

    /**
     * A list value is sent as repeated keys (command=a&command=b), which is
     * how Proxmox reads array parameters such as the guest agent's command.
     *
     * @param  array<string, scalar|list<scalar>>  $data
     */
    public function post(string $path, #[SensitiveParameter] array $data = []): mixed
    {
        return $this->request('POST', $path, $data);
    }

    /**
     * @param  array<string, scalar|list<scalar>>  $data
     */
    public function put(string $path, #[SensitiveParameter] array $data = []): mixed
    {
        return $this->request('PUT', $path, $data);
    }

    /**
     * @param  array<string, scalar>  $query
     */
    public function delete(string $path, array $query = []): mixed
    {
        return $this->request('DELETE', $path, $query);
    }

    /**
     * Send a request, trying each configured host in turn if it can't be reached.
     *
     * @param  array<string, scalar|list<scalar>>  $params
     */
    private function request(string $method, string $path, #[SensitiveParameter] array $params): mixed
    {
        $lastError = 'no hosts configured';
        $tlsFailedHost = null;
        $timedOut = false;
        $timedOutHosts = [];
        $node = $method === 'GET' ? self::nodeOf($path) : null;
        $slow = $node !== null && isset($this->slowNodes[$node]);
        $hosts = ReachableHosts::order($this->connection->hosts, $this->connection->port);

        foreach ($hosts as $host) {
            $attempt = 1;

            while (true) {
                try {
                    $response = $this->send($host, $method, $path, $params, $slow ? self::SLOW_NODE_TIMEOUT : null);

                    // Not for a host that only says that it did not reach the node (596-599).
                    if ($node !== null && $response->status() < 596) {
                        unset($this->slowNodes[$node]);

                        // Another host got the answer, so it was those hosts that are slow.
                        foreach ($timedOutHosts as $slowHost) {
                            ReachableHosts::failed($slowHost, $this->connection->port);
                        }
                    }

                    // pveproxy forwards a request for another node with a fixed 30 s limit and
                    // answers 596-599 when that forwarding fails or times out, while the node
                    // may still be working on it (PVE 9.3.1: a remote migration started after
                    // its 596, 2026-12-16). A write is then as unknown as one whose answer was
                    // lost, and is never sent again or to another host.
                    if ($method !== 'GET' && $response->status() >= 596 && $response->status() <= 599) {
                        throw ProxmoxUnreachable::afterSending($host, $this->errorMessage($response, $path, $params).' (Proxmox lost the connection to the node that handles the request)');
                    }

                    return $this->unwrap($response, $path, $params);
                } catch (ConnectionException $e) {
                    $lastError = $this->connectionErrorSummary($e);
                    $tlsFailedHost ??= $this->isTlsVerificationError($e) ? $host : null;

                    // A write that may have reached this host (a read timeout, a
                    // dropped answer) is never sent to another one: it could run twice.
                    if ($method !== 'GET' && ! $this->wasNotSent($e)) {
                        throw ProxmoxUnreachable::afterSending($host, $lastError);
                    }

                    // Not connected means not sent: trying again is safe for any method.
                    if ($attempt >= self::CONNECT_ATTEMPTS || ! $this->isConnectFailure($e)) {
                        $timedOut = $this->isAnswerTimeout($e);

                        // A node whose network storage went away keeps its few API processes
                        // waiting for it and answers nothing in time (PVE 9.3.1, 2026-12-30).
                        if ($timedOut && $node !== null) {
                            // It may be that node which is slow, not the host that passes the request on.
                            $timedOutHosts[] = $host;

                            if ($slow) {
                                break 2;
                            }
                        } elseif ($timedOut || $this->isConnectFailure($e)) {
                            ReachableHosts::failed($host, $this->connection->port);
                        }

                        continue 2;
                    }

                    $attempt++;
                    Sleep::for(1)->second();
                }
            }
        }

        if ($tlsFailedHost !== null) {
            throw ProxmoxTlsVerificationFailed::forHost($tlsFailedHost);
        }

        if ($timedOut && $node !== null) {
            $this->slowNodes[$node] = true;
        }

        $exception = ProxmoxUnreachable::allHostsFailed($this->connection->hosts, $lastError);
        $exception->timedOut = $timedOut;

        throw $exception;
    }

    /**
     * @param  array<string, scalar|list<scalar>>  $params
     */
    private function send(string $host, string $method, string $path, #[SensitiveParameter] array $params, ?int $timeout = null): Response
    {
        $request = $this->http
            ->setHandler(self::handler())
            ->baseUrl($this->connection->baseUrl($host))
            ->withHeaders(['Authorization' => $this->connection->authorizationHeader()])
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(5)
            ->timeout($timeout ?? $this->connection->timeoutSeconds)
            ->withOptions(['proxy' => '', 'verify' => $this->connection->verifyTls]);

        $path = '/'.ltrim($path, '/');

        return match ($method) {
            'GET' => $request->get($path, $params),
            'DELETE' => $request->delete($params === [] ? $path : $path.'?'.http_build_query($params)),
            'POST' => $request->withBody(self::formEncode($params), 'application/x-www-form-urlencoded')->post($path),
            'PUT' => $request->withBody(self::formEncode($params), 'application/x-www-form-urlencoded')->put($path),
            default => throw new InvalidArgumentException("Unsupported HTTP method {$method}."),
        };
    }

    /** The node a path is about; null for others and for a guest's agent, which is slow by itself. */
    private static function nodeOf(string $path): ?string
    {
        return ! str_contains($path, '/agent/') && preg_match('#^/?nodes/([^/]+)#', $path, $match) === 1 ? $match[1] : null;
    }

    private static function handler(): CurlHandler
    {
        return self::$handler ??= new CurlHandler;
    }

    /**
     * Form-encode parameters, sending a list as repeated keys.
     *
     * @param  array<string, scalar|list<scalar>>  $params
     */
    private static function formEncode(#[SensitiveParameter] array $params): string
    {
        $pairs = [];

        foreach ($params as $key => $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                $item = is_bool($item) ? (int) $item : $item;
                $pairs[] = rawurlencode($key).'='.rawurlencode((string) $item);
            }
        }

        return implode('&', $pairs);
    }

    /** @param array<string, scalar|list<scalar>> $params */
    private function unwrap(Response $response, string $path, #[SensitiveParameter] array $params): mixed
    {
        if ($response->status() === 401) {
            throw ProxmoxAuthenticationFailed::invalidToken();
        }

        if ($response->failed()) {
            throw new ProxmoxRequestFailed($this->errorMessage($response, $path, $params), $response->status());
        }

        return $response->json('data');
    }

    /**
     * Proxmox puts the error summary in the HTTP reason phrase and
     * per-parameter details in an "errors" object.
     *
     * @param  array<string, scalar|list<scalar>>  $params
     */
    private function errorMessage(Response $response, string $path, #[SensitiveParameter] array $params): string
    {
        $message = trim($response->reason());
        $message = $message !== '' ? $message : "HTTP {$response->status()}";
        $errors = $response->json('errors');
        $sensitive = fn (string $field) => self::sensitiveField($field)
            || (strtolower($field) === 'content' && str_ends_with($path, '/agent/file-write'));

        if (is_array($errors) && $errors !== []) {
            $details = [];

            foreach ($errors as $field => $error) {
                $text = is_string($field) && $sensitive($field)
                    ? (string) __('Invalid value.')
                    : (is_scalar($error) ? trim((string) $error) : (string) json_encode($error));
                $details[] = is_string($field) ? "{$field}: {$text}" : $text;
            }

            $message .= ' ('.implode('; ', $details).')';
        }

        // A reason phrase or an error on another field can also repeat a submitted value.
        $values = [$this->connection->tokenSecret];
        foreach (array_filter($params, $sensitive, ARRAY_FILTER_USE_KEY) as $field => $value) {
            foreach ((array) $value as $item) {
                if (is_string($item)) {
                    $values[] = $item;
                    // A target endpoint's API token (remote_migrate): its secret alone may be repeated.
                    if (preg_match('/PVEAPIToken=[^=,]+=([^,]+)/', $item, $token) === 1) {
                        $values[] = $token[1];
                    }
                    if ($field === 'input-data') {
                        $values[] = rtrim($item, "\r\n");
                    }
                }
            }
        }

        $redactions = [];
        foreach (array_filter($values, fn (string $value) => $value !== '') as $value) {
            $redactions[$value] = '[redacted]';
            $redactions[rawurlencode($value)] = '[redacted]';
            $redactions[urlencode($value)] = '[redacted]';
            $redactions[substr(json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1)] = '[redacted]';
        }

        return strtr($message, $redactions);
    }

    private static function sensitiveField(string $field): bool
    {
        return in_array(str_replace(['_', '-'], '', strtolower($field)), [
            'cipassword', 'password', 'rootpassword', 'sshkeys', 'sshpublickeys',
            'token', 'tokensecret', 'apitoken', 'secret', 'ticket', 'vncticket', 'inputdata',
            // remote_migrate's target-endpoint carries the target cluster's token (docs/adr/0037).
            'targetendpoint',
        ], true);
    }

    /**
     * cURL error 60: peer certificate cannot be authenticated with known CA certificates.
     */
    private function isTlsVerificationError(ConnectionException $e): bool
    {
        return str_contains($e->getMessage(), 'cURL error 60')
            || str_contains($e->getMessage(), 'SSL certificate problem');
    }

    /**
     * The TCP connection was never established (curl 7, or 28 in the connect
     * phase), so the request did not reach Proxmox. A dropped first packet on
     * the way to a node shows up like this. Older curl says "Connection timed
     * out after …", curl 8 "Failed to connect to … Timeout was reached" (seen
     * 2026-12-08: a create failed on it, its POST taken as maybe sent).
     */
    private function isConnectFailure(ConnectionException $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'cURL error 7:')
            || (str_contains($message, 'cURL error 28:')
                && (str_contains($message, 'Connection timed out') || str_contains($message, 'Failed to connect to')));
    }

    /** Proxmox was connected, but did not answer in time. */
    private function isAnswerTimeout(ConnectionException $e): bool
    {
        return str_contains($e->getMessage(), 'cURL error 28:') && ! $this->isConnectFailure($e);
    }

    /**
     * Whether the request never left this machine: the host was not
     * resolved, not connected or its certificate refused.
     */
    private function wasNotSent(ConnectionException $e): bool
    {
        return $this->isConnectFailure($e)
            || $this->isTlsVerificationError($e)
            || str_contains($e->getMessage(), 'cURL error 6:');
    }

    private function connectionErrorSummary(ConnectionException $e): string
    {
        // Guzzle messages contain the URL but never the Authorization header.
        return (string) preg_replace('/\s+/', ' ', mb_strimwidth($e->getMessage(), 0, 300, '…'));
    }
}

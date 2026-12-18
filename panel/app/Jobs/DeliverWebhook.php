<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Notifications\AdminNotifier;
use App\Domain\Webhooks\WebhookDns;
use App\Domain\Webhooks\WebhookSignature;
use App\Enums\WebhookDeliveryStatus;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Network\Cidr;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one webhook delivery (docs/adr/0013). Only a 2xx answer counts as
 * delivered; otherwise the delivery is queued again with a growing delay
 * until MAX_ATTEMPTS, then marked failed. Manual sends (test events, sending
 * again from the admin panel) are tried once.
 */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    /** Seconds to wait after each failed attempt (MAX_ATTEMPTS - 1 entries). */
    public const DELAYS = [60, 300, 1800, 3600, 7200, 21600, 43200];

    public const MAX_ATTEMPTS = 8;

    public const TIMEOUT_SECONDS = 10;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public WebhookDelivery $delivery, public bool $retry = true) {}

    public function handle(): void
    {
        $delivery = $this->delivery->fresh();

        if ($delivery === null || $delivery->status !== WebhookDeliveryStatus::Pending) {
            return;
        }

        /** @var WebhookEndpoint $endpoint */
        $endpoint = $delivery->endpoint;

        // Retries stop when an administrator disables the endpoint.
        if ($this->retry && ! $endpoint->active) {
            $delivery->forceFill([
                'status' => WebhookDeliveryStatus::Failed,
                'error' => 'The endpoint is disabled.',
                'next_attempt_at' => null,
            ])->save();

            return;
        }

        [$responseStatus, $error] = $this->send($endpoint, $delivery);
        $attempts = $delivery->attempts + 1;

        if ($error === null) {
            $delivery->forceFill([
                'status' => WebhookDeliveryStatus::Succeeded,
                'attempts' => $attempts,
                'response_status' => $responseStatus,
                'error' => null,
                'next_attempt_at' => null,
                'delivered_at' => now(),
            ])->save();
            $endpoint->forceFill(['failure_count' => 0])->save();

            return;
        }

        $this->recordFailure($delivery, $endpoint, $attempts, $responseStatus, $error);
    }

    /**
     * The job itself failed (it ran past its timeout, or threw): the delivery
     * would stay pending for good. It counts as a failed attempt, retried or
     * given up like any other.
     */
    public function failed(?Throwable $e): void
    {
        $delivery = $this->delivery->fresh();

        if ($delivery === null || $delivery->status !== WebhookDeliveryStatus::Pending) {
            return;
        }

        /** @var WebhookEndpoint $endpoint */
        $endpoint = $delivery->endpoint;

        $this->recordFailure($delivery, $endpoint, $delivery->attempts + 1, null, 'The delivery job failed ('.($e === null ? 'unknown error' : class_basename($e)).').');
    }

    private function recordFailure(WebhookDelivery $delivery, WebhookEndpoint $endpoint, int $attempts, ?int $responseStatus, string $error): void
    {
        $retryAt = $this->retry && $attempts < self::MAX_ATTEMPTS
            ? now()->addSeconds(self::DELAYS[min($attempts, count(self::DELAYS)) - 1])
            : null;

        $delivery->forceFill([
            'status' => $retryAt !== null ? WebhookDeliveryStatus::Pending : WebhookDeliveryStatus::Failed,
            'attempts' => $attempts,
            'response_status' => $responseStatus,
            'error' => Str::limit($error, 990),
            'next_attempt_at' => $retryAt,
        ])->save();

        if ($retryAt !== null) {
            self::dispatch($delivery)->delay($retryAt);
        } else {
            $endpoint->increment('failure_count');

            // Administrators hear of a delivery that gave up, not of a test or "send again" they started.
            if ($this->retry) {
                app(AdminNotifier::class)->webhookFailed($delivery);
            }
        }
    }

    /**
     * @return array{int|null, string|null} the HTTP status and an error, null when delivered
     */
    private function send(WebhookEndpoint $endpoint, WebhookDelivery $delivery): array
    {
        $target = $this->connectionTarget($endpoint->url);

        if ($target === null || ! defined('CURLOPT_CONNECT_TO')) {
            return [null, 'Refused webhook target address.'];
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(5)
                ->withoutRedirecting()
                // The original URL still controls the HTTP Host and TLS certificate name.
                // Stream the response so a hostile receiver cannot exhaust worker memory with a huge body.
                ->withOptions(['proxy' => '', 'stream' => true, 'curl' => [CURLOPT_CONNECT_TO => [$target]]])
                ->withUserAgent('Proxmotion-Webhooks/1.0')
                ->withHeaders([
                    'Proxmotion-Webhook-Id' => $delivery->event_id,
                    'Proxmotion-Webhook-Event' => $delivery->event,
                    WebhookSignature::HEADER => WebhookSignature::header($endpoint->secret, $delivery->payload, now()->getTimestamp()),
                ])
                ->withBody($delivery->payload, 'application/json')
                ->post($endpoint->url);

            $status = $response->status();
            $successful = $response->successful();
            $response->toPsrResponse()->getBody()->close();
        } catch (ConnectionException $e) {
            return [null, 'Connection failed: '.$e->getMessage()];
        }

        return $successful
            ? [$status, null]
            : [$status, 'HTTP '.$status];
    }

    /**
     * Refuse loopback, unspecified, link-local and IPv6 multicast targets, NAT64
     * addresses (which reach any IPv4 address through a NAT64 gateway), and the
     * instance metadata services of AWS (IPv6) and Alibaba Cloud.
     * Private LAN addresses (e.g. 10.0.0.0/8) remain allowed for internal billing servers.
     */
    private function connectionTarget(string $url): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true) || ! isset($parts['host'])) {
            return null;
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $hostname = rtrim($host, '.');

        if ($hostname === '' || $hostname === 'localhost' || str_ends_with($hostname, '.localhost')) {
            return null;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : app(WebhookDns::class)->addresses($host);

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false || self::isForbiddenIp($address)) {
                return null;
            }
        }

        if ($addresses === []) {
            return null;
        }

        // IPv4 first: the panel often runs where only IPv4 is routed (Docker's default
        // network), and every receiver with an AAAA record has an A record too, mostly.
        usort($addresses, fn (string $a, string $b) => str_contains($a, ':') <=> str_contains($b, ':'));
        $address = $addresses[0];
        $destination = str_contains($address, ':') ? "[{$address}]" : $address;
        $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);

        return "::{$destination}:{$port}";
    }

    private static function isForbiddenIp(string $ip): bool
    {
        $packed = inet_pton($ip);

        if (is_string($packed) && str_starts_with($packed, str_repeat(chr(0), 10).chr(255).chr(255))) {
            $ip = (string) inet_ntop(substr($packed, 12));
        }

        foreach ([
            '0.0.0.0/8',
            '127.0.0.0/8',
            '169.254.0.0/16',
            '100.100.100.200/32',
            '224.0.0.0/4',
            '::/96',
            '::1/128',
            '::ffff:0:0:0/96',
            'fe80::/10',
            'fd00:ec2::254/128',
            '64:ff9b::/96',
            '64:ff9b:1::/48',
            'ff00::/8',
        ] as $range) {
            if (Cidr::parse($range)->contains($ip)) {
                return true;
            }
        }

        return false;
    }
}

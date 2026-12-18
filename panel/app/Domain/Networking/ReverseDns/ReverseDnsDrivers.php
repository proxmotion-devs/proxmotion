<?php

declare(strict_types=1);

namespace App\Domain\Networking\ReverseDns;

use App\Models\DnsProvider;
use App\Support\Network\OutboundTarget;
use Illuminate\Http\Client\Factory as HttpFactory;

/**
 * Builds the driver of a DNS provider. A pool without a provider is "record only".
 */
final readonly class ReverseDnsDrivers
{
    public function __construct(private HttpFactory $http, private OutboundTarget $outbound) {}

    public function for(?DnsProvider $provider): ReverseDnsDriver
    {
        return match ($provider?->driver) {
            'powerdns' => new PowerDnsDriver(
                $this->http,
                $this->outbound,
                (string) ($provider->options['api_url'] ?? ''),
                (string) ($provider->options['server_id'] ?? 'localhost'),
                (string) ($provider->credentials['api_key'] ?? ''),
            ),
            default => new RecordOnlyDriver,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Network;

use App\Domain\Webhooks\WebhookDns;

/**
 * Where the panel may send a request to an address administrators entered
 * (webhook receivers, the PowerDNS API). Refuses loopback, unspecified,
 * link-local and IPv6 multicast targets, NAT64 addresses (which reach any
 * IPv4 address through a NAT64 gateway), and the instance metadata services
 * of AWS (IPv6) and Alibaba Cloud. Private LAN addresses (e.g. 10.0.0.0/8)
 * stay allowed for internal billing and DNS servers.
 *
 * The answer is a CURLOPT_CONNECT_TO entry pinning the connection to the
 * address that was checked, so a second DNS answer cannot move it elsewhere;
 * the original URL still sets the HTTP Host and the TLS certificate name.
 */
final readonly class OutboundTarget
{
    private const FORBIDDEN = ['0.0.0.0/8', '127.0.0.0/8', '168.63.129.16/32', '169.254.0.0/16', '100.100.100.200/32', '224.0.0.0/4', '240.0.0.0/4', '::/96', '::ffff:0:0/96', '::ffff:0:0:0/96', '::1/128', 'fe80::/10', 'fd00:ec2::254/128', '64:ff9b::/96', '64:ff9b:1::/48', '2001::/32', '2002::/16', 'ff00::/8'];

    public function __construct(private WebhookDns $dns) {}

    public function connectTo(string $url): ?string
    {
        if (! defined('CURLOPT_CONNECT_TO')) {
            return null;
        }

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
            : $this->dns->addresses($host);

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

    public static function isForbiddenIp(string $ip): bool
    {
        $packed = inet_pton($ip);

        if (is_string($packed) && str_starts_with($packed, str_repeat(chr(0), 10).chr(255).chr(255))) {
            $ip = (string) inet_ntop(substr($packed, 12));
        }

        foreach (self::FORBIDDEN as $range) {
            if (Cidr::parse($range)->contains($ip)) {
                return true;
            }
        }

        return false;
    }
}

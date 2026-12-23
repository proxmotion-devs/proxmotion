<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\IpUtils;

final class StorageConnection
{
    /**
     * Never a place to keep archives: this host, link-local and cloud metadata
     * addresses, multicast, and IPv6 forms that hide an IPv4 address. Private
     * networks are allowed, since administrators keep their NAS or MinIO there.
     */
    private const array REFUSED = [
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4', '240.0.0.0/4',
        '100.100.100.200/32', '168.63.129.16/32', '192.0.0.0/24',
        '::/96', '::ffff:0:0/96', '64:ff9b::/96', '2002::/16', 'fe80::/10', 'ff00::/8', 'fd00:ec2::/32',
    ];

    /** Resolve once per connection. Both transports connect to this literal address. */
    public static function address(string $host, bool $ipv4 = false): string
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $addresses = [$host];
        } else {
            if (! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || ! preg_match('/[a-z]/i', $host)) {
                throw new RuntimeException;
            }
            $addresses = [];
            foreach (dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                if (isset($record['ip']) || isset($record['ipv6'])) {
                    $addresses[] = $record['ip'] ?? $record['ipv6'];
                }
            }
        }
        if ($ipv4) {
            $addresses = array_values(array_filter($addresses, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false));
        }
        foreach ($addresses as $ip) {
            if (IpUtils::checkIp($ip, self::REFUSED)) {
                throw new RuntimeException;
            }
        }

        return $addresses[0] ?? throw new RuntimeException;
    }

    /** An IPv6 address needs brackets wherever a port follows it. */
    public static function literal(string $ip): string
    {
        return str_contains($ip, ':') ? '['.$ip.']' : $ip;
    }

    public static function verify(string|false $hostKey, string $expected): void
    {
        $bytes = base64_decode(explode(' ', (string) $hostKey)[1] ?? '', true);
        if (! $bytes || ! hash_equals('SHA256:'.rtrim(base64_encode(hash('sha256', $bytes, true)), '='), $expected)) {
            throw new RuntimeException;
        }
    }

    /** @param array<string,mixed> $config */
    public static function sftp(#[SensitiveParameter] array $config): SFTP
    {
        $client = new SFTP(self::literal(self::address($config['host'])), (int) $config['port'], 10);
        $client->setTimeout(30);
        self::verify($client->getServerPublicHostKey(), $config['fingerprint']);
        $auth = isset($config['private_key']) ? PublicKeyLoader::loadPrivateKey($config['private_key']) : $config['password'];
        if (! $client->login($config['username'], $auth)) {
            throw new RuntimeException;
        }
        $client->disableStatCache();

        return $client;
    }

    /** Check every ancestor with lstat, including the configured root. */
    public static function checkPath(SFTP $client, string $path, bool $directory = false): void
    {
        $current = '';
        foreach (explode('/', ltrim($path, '/')) as $part) {
            $current .= '/'.$part;
            $mode = $client->lstat($current)['mode'] ?? 0;
            if (($mode & 0170000) !== ($directory || $current !== $path ? 0040000 : 0100000)) {
                throw new RuntimeException;
            }
        }
    }
}

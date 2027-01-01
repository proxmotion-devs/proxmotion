<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Support\Network\Cidr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/** The module supplies a name. Only the signed package supplies the full public URL. */
final class ModuleFeed
{
    private const int LIMIT = 65536;

    // Explicitly exclude special-purpose ranges in addition to the runtime filter.
    private const array SPECIAL = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    public static function valid(string $url): bool
    {
        return strlen($url) <= 512 && filter_var($url, FILTER_VALIDATE_URL) === $url
            && preg_match('~\Ahttps://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}/[A-Za-z0-9_./-]*\z~', $url) === 1;
    }

    public static function read(string $url): mixed
    {
        abort_unless(self::valid($url), 403);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $answer = Process::timeout(2)->run(['getent', 'ahostsv4', '--', $host])->throw()->output();
        $address = strtok($answer, " \t\n");
        if (! is_string($address) || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== $address || $address === '168.63.129.16'
            || array_any(self::SPECIAL, fn (string $range): bool => Cidr::parse($range)->contains($address))) {
            throw new RuntimeException;
        }
        $response = Http::withoutRedirecting()->acceptJson()->withOptions([
            'proxy' => '', 'decode_content' => false, 'timeout' => 4, 'connect_timeout' => 2,
            'curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$address}"]],
            'progress' => static function (float $total, float $downloaded): void {
                if (max($total, $downloaded) > self::LIMIT) {
                    throw new RuntimeException;
                }
            },
        ])->get($url);
        if (! $response->ok() || strlen($response->body()) > self::LIMIT) {
            throw new RuntimeException;
        }

        return json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR);
    }
}

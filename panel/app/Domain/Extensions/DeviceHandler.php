<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Sends one request to a device. Guzzle's own handlers refuse to pin a public
 * key, which is how a device with a certificate of its own is recognised.
 */
final readonly class DeviceHandler
{
    private const int MAX_BYTES = 4194304;

    /**
     * Without DHE: older controllers (an iDRAC8 with firmware 2.60 for one) choose it with a 1024-bit
     * group, which OpenSSL refuses, though they offer better ciphers. TLS 1.3 is not affected.
     */
    public const string CIPHERS = 'DEFAULT:!DHE';

    /** @param string $address the checked address, an IPv6 address in brackets */
    public function __construct(private string $host, private int $port, private string $address, private ?string $publicKey, private int $seconds) {}

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $curl = curl_init();
        $headers = [];
        $body = '';
        $tooLarge = false;
        $uri = (string) $request->getUri() ?: throw new RequestRefused('The request has no address.');
        curl_setopt_array($curl, [
            CURLOPT_URL => $uri,
            CURLOPT_RESOLVE => ["{$this->host}:{$this->port}:{$this->address}"],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1, CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->seconds), CURLOPT_TIMEOUT => $this->seconds,
            // A pinned key identifies the device better than any authority; without one the certificate must be trusted.
            CURLOPT_SSL_VERIFYPEER => $this->publicKey === null, CURLOPT_SSL_VERIFYHOST => $this->publicKey === null ? 2 : 0,
            CURLOPT_SSL_CIPHER_LIST => self::CIPHERS,
            CURLOPT_HTTPHEADER => ['Expect:', ...array_map(fn (string $name): string => $name.': '.$request->getHeaderLine($name), array_values(array_filter(array_map(strval(...), array_keys($request->getHeaders())), fn (string $name): bool => strtolower($name) !== 'content-length')))],
            CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = []; // The answer after a digest challenge replaces the challenge.
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[trim($name)][] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($curl, string $data) use (&$body, &$tooLarge): int {
                $tooLarge = strlen($body) + strlen($data) > self::MAX_BYTES;
                $body .= $tooLarge ? '' : $data;

                return $tooLarge ? 0 : strlen($data);
            },
        ]);
        if ($request->getMethod() === 'POST') {
            curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => (string) $request->getBody()]);
        }
        if ($this->publicKey !== null && $this->publicKey !== '') {
            curl_setopt($curl, CURLOPT_PINNEDPUBLICKEY, $this->publicKey);
        }
        foreach ([CURLOPT_HTTPAUTH, CURLOPT_USERPWD] as $option) {
            if (isset($options['curl'][$option])) {
                curl_setopt($curl, $option, $options['curl'][$option]);
            }
        }

        $done = curl_exec($curl);
        if ($done === false) {
            throw match (true) {
                $tooLarge => new RequestRefused('The device sent more than 4 MB.'),
                curl_errno($curl) === 90 => new RequestRefused('The device has another TLS key than the one that was accepted for it.'),
                curl_errno($curl) === 60 => new RequestRefused('The certificate of the device is not trusted.'),
                default => new ConnectException('The device did not answer: '.curl_error($curl), $request),
            };
        }

        return Create::promiseFor(new Response(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $headers, $body));
    }
}

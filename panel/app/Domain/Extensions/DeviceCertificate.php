<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Domain\Backups\StorageConnection;
use OpenSSLCertificate;
use RuntimeException;

/**
 * The certificate a device shows, for an administrator to compare with the
 * device before its key is pinned (docs/adr/0109 §9). Nothing is sent to it.
 */
final readonly class DeviceCertificate
{
    private function __construct(
        public string $publicKey,
        /** SHA-256 of the certificate, as browsers and devices show it. */
        public string $fingerprint,
        public string $subject,
        public ?int $expires,
    ) {}

    /** @throws RuntimeException when the address is not allowed or no TLS server answers there */
    public static function of(string $host, int $port): self
    {
        $address = StorageConnection::literal(app(DeviceAddress::class)->of($host));
        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true, 'peer_name' => trim($host, '[]'),
            'ciphers' => DeviceHandler::CIPHERS,
        ]]);
        $socket = @stream_socket_client("ssl://{$address}:{$port}", $code, $error, 10, STREAM_CLIENT_CONNECT, $context);
        $certificate = $socket === false ? null : (stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null);
        if ($socket !== false) {
            fclose($socket);
        }
        $key = $certificate instanceof OpenSSLCertificate ? openssl_pkey_get_public($certificate) : false;
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if (! $certificate instanceof OpenSSLCertificate || $details === false) {
            throw new RuntimeException('No certificate.');
        }
        $parsed = openssl_x509_parse($certificate) ?: [];
        $name = $parsed['subject']['CN'] ?? $parsed['name'] ?? '';
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', (string) $details['key']));

        return new self('sha256//'.base64_encode(hash('sha256', $der, true)), strtoupper(implode(':', str_split((string) openssl_x509_fingerprint($certificate, 'sha256'), 2))),
            mb_substr(mb_scrub(is_array($name) ? (string) reset($name) : (string) $name), 0, 200), isset($parsed['validTo_time_t']) ? (int) $parsed['validTo_time_t'] : null);
    }
}

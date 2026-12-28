<?php

declare(strict_types=1);

namespace App\Support\Ssh;

/**
 * A detached signature made with `ssh-keygen -Y sign` and an Ed25519 key, the
 * way releases are signed (OpenSSH's PROTOCOL.sshsig). Checked here because the
 * panel's container has no ssh-keygen.
 */
final class Signature
{
    /** @param  string  $publicKey  the base64 part of an ssh-ed25519 key */
    public static function verify(string $message, string $armored, string $publicKey, string $namespace): bool
    {
        if (preg_match('~\A-----BEGIN SSH SIGNATURE-----\s+([A-Za-z0-9+/=\s]{1,4096}?)\s*-----END SSH SIGNATURE-----\s*\z~', $armored, $match) !== 1) {
            return false;
        }
        $blob = (string) base64_decode((string) preg_replace('/\s+/', '', $match[1]), true);
        if (! str_starts_with($blob, "SSHSIG\0\0\0\1")) {
            return false;
        }
        $fields = self::strings(substr($blob, 10));
        if ($fields === null || count($fields) !== 5) {
            return false;
        }
        [$key, $signedNamespace, $reserved, $hash, $signature] = $fields;
        $keyParts = self::strings($key);
        $signatureParts = self::strings($signature);
        if ($signedNamespace !== $namespace || ! in_array($hash, ['sha256', 'sha512'], true) || ! hash_equals((string) base64_decode($publicKey, true), $key)
            || $keyParts === null || count($keyParts) !== 2 || $keyParts[0] !== 'ssh-ed25519' || strlen($keyParts[1]) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $signatureParts === null || count($signatureParts) !== 2 || $signatureParts[0] !== 'ssh-ed25519' || strlen($signatureParts[1]) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signatureParts[1],
            'SSHSIG'.self::pack($namespace).self::pack($reserved).self::pack($hash).self::pack(hash($hash, $message, true)), $keyParts[1]);
    }

    public static function pack(string $value): string
    {
        return pack('N', strlen($value)).$value;
    }

    /** @return list<string>|null null when the lengths do not fit */
    private static function strings(string $blob): ?array
    {
        $found = [];
        while ($blob !== '') {
            $length = strlen($blob) < 4 ? null : (unpack('N', $blob)[1] ?? null);
            if (! is_int($length) || strlen($blob) < 4 + $length) {
                return null;
            }
            $found[] = substr($blob, 4, $length);
            $blob = substr($blob, 4 + $length);
        }

        return $found;
    }
}

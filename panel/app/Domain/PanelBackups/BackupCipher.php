<?php

declare(strict_types=1);

namespace App\Domain\PanelBackups;

/**
 * Encrypts panel backup archives in chunks (docs/adr/0068 §2): a STREAM
 * construction over AES-256-GCM with a key per file derived by HKDF, the
 * chunk counter in the nonce and the final flag in the associated data, so
 * reordered, dropped, truncated or altered chunks never decrypt.
 *
 *   "PMXBAK1\n" | file id (16)
 *   chunk*: final (1) | length (4, big-endian) | ciphertext | tag (16)
 */
final class BackupCipher
{
    public const string MAGIC = "PMXBAK1\n";

    private const int ID_BYTES = 16;

    private const int TAG_BYTES = 16;

    private const int CHUNK_BYTES = 1048576;

    private const string INFO = 'proxmotion panel backup v1';

    public function __construct(private readonly string $key)
    {
        if (strlen($key) !== 32) {
            throw new PanelBackupFailed('The backup key must be 32 bytes.');
        }
    }

    /**
     * Encrypt $source into $target and return the SHA-256 of what was written.
     */
    public function encrypt(string $source, string $target): string
    {
        $in = $this->open($source, 'rb');
        $out = $this->open($target, 'xb');
        $hash = hash_init('sha256');

        try {
            $id = random_bytes(self::ID_BYTES);
            $header = self::MAGIC.$id;
            $key = $this->fileKey($id);
            $this->write($out, $header, $hash);

            $counter = 0;
            $chunk = $this->read($in, self::CHUNK_BYTES);

            do {
                $next = $this->read($in, self::CHUNK_BYTES);
                $final = $next === '';
                $flag = $final ? "\x01" : "\x00";
                $tag = '';
                $cipher = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $this->nonce($counter), $tag, $this->aad($header, $counter, $flag), self::TAG_BYTES);

                if ($cipher === false) {
                    throw new PanelBackupFailed('The archive could not be encrypted.');
                }

                $this->write($out, $flag.pack('N', strlen($cipher)).$cipher.$tag, $hash);
                $chunk = $next;
                $counter++;
            } while (! $final);
        } finally {
            fclose($in);
            fclose($out);
        }

        return hash_final($hash);
    }

    /**
     * Decrypt $source into $target; anything but an intact archive throws.
     */
    public function decrypt(string $source, string $target): void
    {
        $in = $this->open($source, 'rb');
        $out = $this->open($target, 'xb');

        try {
            $header = $this->read($in, strlen(self::MAGIC) + self::ID_BYTES);

            if (strlen($header) !== strlen(self::MAGIC) + self::ID_BYTES || ! str_starts_with($header, self::MAGIC)) {
                throw new PanelBackupFailed('This file is not a Proxmotion panel backup.');
            }

            $key = $this->fileKey(substr($header, strlen(self::MAGIC)));
            $counter = 0;

            while (true) {
                $prefix = $this->read($in, 5);

                if (strlen($prefix) !== 5) {
                    throw new PanelBackupFailed('The archive is incomplete.');
                }

                $flag = $prefix[0];
                $length = unpack('N', substr($prefix, 1))[1] ?? 0;

                if (! in_array($flag, ["\x00", "\x01"], true) || $length > self::CHUNK_BYTES) {
                    throw new PanelBackupFailed('The archive is damaged.');
                }

                $cipher = $this->read($in, (int) $length);
                $tag = $this->read($in, self::TAG_BYTES);

                if (strlen($cipher) !== $length || strlen($tag) !== self::TAG_BYTES) {
                    throw new PanelBackupFailed('The archive is incomplete.');
                }

                $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $this->nonce($counter), $tag, $this->aad($header, $counter, $flag));

                if ($plain === false) {
                    throw new PanelBackupFailed('The archive could not be decrypted: it is damaged or was encrypted with another backup key.');
                }

                if (fwrite($out, $plain) !== strlen($plain)) {
                    throw new PanelBackupFailed('The archive could not be written.');
                }

                $counter++;

                if ($flag === "\x01") {
                    break;
                }
            }

            if ($this->read($in, 1) !== '') {
                throw new PanelBackupFailed('The archive has data after its end.');
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    private function fileKey(string $id): string
    {
        return hash_hkdf('sha256', $this->key, 32, self::INFO, $id);
    }

    private function nonce(int $counter): string
    {
        return "\0\0\0\0".pack('J', $counter);
    }

    private function aad(string $header, int $counter, string $flag): string
    {
        return $header.pack('J', $counter).$flag;
    }

    /** @return resource */
    private function open(string $path, string $mode)
    {
        $handle = @fopen($path, $mode);

        if ($handle === false) {
            throw new PanelBackupFailed('The file :file could not be opened.', ['file' => basename($path)]);
        }

        return $handle;
    }

    /** @param resource $handle */
    private function read($handle, int $bytes): string
    {
        $data = '';

        if ($bytes < 1) {
            return '';
        }

        while (strlen($data) < $bytes && ! feof($handle)) {
            $part = fread($handle, max(1, $bytes - strlen($data)));

            if ($part === false) {
                throw new PanelBackupFailed('The file could not be read.');
            }

            if ($part === '') {
                break;
            }

            $data .= $part;
        }

        return $data;
    }

    /**
     * @param  resource  $handle
     */
    private function write($handle, string $data, \HashContext $hash): void
    {
        if (fwrite($handle, $data) !== strlen($data)) {
            throw new PanelBackupFailed('The archive could not be written.');
        }

        hash_update($hash, $data);
    }
}

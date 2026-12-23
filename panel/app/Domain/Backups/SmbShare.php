<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use RuntimeException;
use SensitiveParameter;

/**
 * One folder of a Windows or Samba share (docs/adr/0084), e.g. of a QNAP or
 * Synology NAS, through the PHP extension smbclient (libsmbclient).
 */
class SmbShare
{
    private const int PIECE = 1048576;

    private const array NOT_THERE = [2, 20];

    /** @var resource|null */
    private $state = null;

    private string $url = '';

    /** @param  array<string, mixed>  $config  host, share, base, username, password, domain */
    public function __construct(#[SensitiveParameter] private readonly array $config) {}

    public static function supported(): bool
    {
        return extension_loaded('smbclient');
    }

    /** Bytes of a file, null when there is none. */
    public function size(string $name): ?int
    {
        $state = $this->state();
        $stat = @smbclient_stat($state, $this->path($name));

        if ($stat === false) {
            return in_array(smbclient_state_errno($state), self::NOT_THERE, true) ? null : throw $this->failed();
        }

        // Not a folder of that name.
        return (($stat['mode'] ?? 0) & 0170000) === 0100000 ? (int) $stat['size'] : throw new RuntimeException('Not a file.');
    }

    public function read(string $name, int $offset, int $length): string
    {
        $state = $this->state();
        $file = @smbclient_open($state, $this->path($name), 'r') ?: throw $this->failed();

        try {
            if (@smbclient_lseek($state, $file, $offset, SEEK_SET) !== $offset) {
                throw $this->failed();
            }

            $data = '';

            while (($left = $length - strlen($data)) > 0) {
                $piece = @smbclient_read($state, $file, min(self::PIECE, $left));

                if (! is_string($piece)) {
                    throw $this->failed();
                }

                if ($piece === '') {
                    break;
                }

                $data .= $piece;
            }

            return $data;
        } finally {
            @smbclient_close($state, $file);
        }
    }

    /**
     * Write a stream from its start to the end at $offset of the file.
     *
     * @param  resource  $stream
     */
    public function write(string $name, int $offset, $stream): void
    {
        $state = $this->state();
        $path = $this->path($name);
        // A new file starts empty; a part that is sent again goes over itself.
        $file = ($offset === 0 ? @smbclient_creat($state, $path, 0600) : @smbclient_open($state, $path, 'r+')) ?: throw $this->failed();
        $closed = false;

        try {
            if ($offset > 0 && @smbclient_lseek($state, $file, $offset, SEEK_SET) !== $offset) {
                throw $this->failed();
            }

            while (! feof($stream)) {
                $data = fread($stream, self::PIECE);

                if ($data === false) {
                    throw new RuntimeException('The data could not be read.');
                }

                while ($data !== '') {
                    $written = @smbclient_write($state, $file, $data);

                    if (! is_int($written) || $written < 1) {
                        throw $this->failed();
                    }

                    $data = substr($data, $written);
                }
            }

            // A full disk may only show here.
            $closed = true;

            if (@smbclient_close($state, $file) === false) {
                throw $this->failed();
            }
        } finally {
            if (! $closed) {
                @smbclient_close($state, $file);
            }
        }
    }

    /** A file that is not there is fine. */
    public function delete(string $name): void
    {
        $state = $this->state();

        if (! @smbclient_unlink($state, $this->path($name)) && ! in_array(smbclient_state_errno($state), self::NOT_THERE, true)) {
            throw $this->failed();
        }
    }

    private function path(string $name): string
    {
        $parts = array_filter(explode('/', (string) ($this->config['base'] ?? '').'/'.$name), static fn (string $part): bool => $part !== '');

        if (array_intersect($parts, ['.', '..']) !== []) {
            throw new RuntimeException('Not a file name.');
        }

        return $this->url.'/'.implode('/', array_map(rawurlencode(...), $parts));
    }

    /** @return resource */
    private function state()
    {
        if ($this->state !== null) {
            return $this->state;
        }

        if (! self::supported()) {
            throw new RuntimeException('The PHP extension smbclient is not installed.');
        }

        // The addresses of libsmbclient have no place for IPv6.
        $this->url = 'smb://'.StorageConnection::address((string) $this->config['host'], ipv4: true).'/'.rawurlencode((string) $this->config['share']);
        $state = smbclient_state_new();
        smbclient_option_set($state, SMBCLIENT_OPT_TIMEOUT, 20000);
        smbclient_option_set($state, SMBCLIENT_OPT_AUTO_ANONYMOUS_LOGIN, false);
        // Encrypts where the server can and signs otherwise: libsmbclient opens the
        // share all the same when it cannot encrypt, so only the server can insist on it.
        smbclient_option_set($state, SMBCLIENT_OPT_ENCRYPT_LEVEL, SMBCLIENT_ENCRYPTLEVEL_REQUIRE);

        if (! @smbclient_state_init($state, (string) ($this->config['domain'] ?? '') ?: 'WORKGROUP', (string) $this->config['username'], (string) $this->config['password'])) {
            throw new RuntimeException('The SMB client could not be started.');
        }

        return $this->state = $state;
    }

    /** What went wrong, in words an administrator can use. */
    private function failed(): RuntimeException
    {
        $code = $this->state === null ? 0 : smbclient_state_errno($this->state);

        return new RuntimeException(match ($code) {
            1, 13 => 'The file server refused the account or the access.',
            2, 20 => 'The share or the folder does not exist.',
            27, 28, 122 => 'The share is full.',
            110, 111, 113, 101 => 'The file server could not be reached.',
            default => "The file server answered with error {$code}.",
        }, $code);
    }
}

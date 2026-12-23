<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Models\Backup;
use Carbon\CarbonImmutable;
use DeflateContext;
use Generator;
use GuzzleHttp\Handler\StreamHandler;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;

/**
 * A backup on a Proxmox Backup Server, given out as one .tar.gz with the raw
 * images of the server's disks (docs/adr/0085). Proxmox Backup Server puts a
 * disk together from its chunks while it is read, from the start only, and the
 * packed size is not known before the end.
 */
final readonly class PbsBackup
{
    private const int PIECE = 1048576;

    private const int BLOCK = 512;

    /**
     * @param  array<string, mixed>  $config  host, port, datastore, namespace, username, password, fingerprint
     */
    public function __construct(#[SensitiveParameter] private array $config, private int $vmid, private int $time) {}

    /**
     * When the backup of a volume ID like pbs:backup/vm/100/2026-12-23T01:00:00Z
     * was taken; null for anything else, e.g. of a container.
     */
    public static function time(Backup $backup): ?int
    {
        $pattern = '~\A'.preg_quote($backup->storage, '~').':backup/vm/'.$backup->vmid.'/(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z)\z~';

        return preg_match($pattern, $backup->volume, $matches) === 1 ? CarbonImmutable::parse($matches[1])->getTimestamp() : null;
    }

    /**
     * The disk images and their sizes in bytes.
     *
     * @return array<string, int>
     */
    public function disks(): array
    {
        $snapshots = $this->get('snapshots', ['backup-type' => 'vm', 'backup-id' => (string) $this->vmid])->json('data');
        $disks = [];

        foreach (is_array($snapshots) ? $snapshots : [] as $snapshot) {
            if (($snapshot['backup-time'] ?? null) !== $this->time || (string) ($snapshot['backup-id'] ?? '') !== (string) $this->vmid) {
                continue;
            }

            foreach ($snapshot['files'] ?? [] as $file) {
                if (preg_match('/\A(drive-[a-z0-9-]+\.img)\.fidx\z/', (string) ($file['filename'] ?? ''), $name) !== 1) {
                    continue;
                }

                // Only the holder of the key could read it.
                if (($file['crypt-mode'] ?? 'none') === 'encrypt' || ! is_int($file['size'] ?? null) || $file['size'] < 1) {
                    throw new RuntimeException('The backup cannot be read.');
                }

                $disks[$name[1]] = $file['size'];
            }
        }

        return $disks === [] ? throw new RuntimeException('The backup has no disks.') : $disks;
    }

    /** Whether the backup is there and its first disk can be read. */
    public function check(): void
    {
        foreach ($this->disk((string) array_key_first($this->disks())) as $piece) {
            return;
        }

        throw new RuntimeException('The disk is empty.');
    }

    /**
     * The whole archive in pieces. A disk that ends early throws, and the
     * archive then lacks its end, so it cannot be unpacked by mistake.
     *
     * @param  array<string, int>  $disks
     * @return Generator<int, string>
     */
    public function chunks(array $disks): Generator
    {
        // Mostly empty space: the fastest level already removes it.
        $gzip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 1]);

        if ($gzip === false) {
            throw new RuntimeException('The archive could not be started.');
        }

        foreach ($disks as $name => $size) {
            yield from $this->pack($gzip, $this->header($name, $size));
            $read = 0;

            foreach ($this->disk($name) as $piece) {
                $read += strlen($piece);

                if ($read > $size) {
                    break;
                }

                yield from $this->pack($gzip, $piece);
            }

            if ($read !== $size) {
                throw new RuntimeException('The disk did not arrive whole.');
            }

            yield from $this->pack($gzip, str_repeat("\0", (self::BLOCK - $size % self::BLOCK) % self::BLOCK));
        }

        yield from $this->pack($gzip, str_repeat("\0", 2 * self::BLOCK), ZLIB_FINISH);
    }

    /** @return Generator<int, string> */
    private function pack(DeflateContext $gzip, string $data, int $flush = ZLIB_NO_FLUSH): Generator
    {
        $packed = deflate_add($gzip, $data, $flush);

        if ($packed === false) {
            throw new RuntimeException('The archive could not be packed.');
        }

        if ($packed !== '') {
            yield $packed;
        }
    }

    /** @return Generator<int, string> */
    private function disk(string $name): Generator
    {
        $body = $this->get('download-decoded', [
            'backup-type' => 'vm', 'backup-id' => (string) $this->vmid, 'backup-time' => $this->time, 'file-name' => $name.'.fidx',
        ])->toPsrResponse()->getBody();

        try {
            while (! $body->eof()) {
                $piece = $body->read(self::PIECE);

                if ($piece !== '') {
                    yield $piece;
                } elseif ($body->getMetadata('timed_out') === true) {
                    // Without this a server that went silent is waited for without end.
                    throw new RuntimeException('The backup server stopped sending.');
                }
            }
        } finally {
            $body->close();
        }
    }

    /** @param array<string, string|int> $query */
    private function get(string $path, array $query): Response
    {
        $host = StorageConnection::literal(StorageConnection::address((string) $this->config['host']));
        $namespace = (string) ($this->config['namespace'] ?? '');

        // PHP's own streams, never curl: only they know this option, and without the
        // fingerprint nothing would check whom the token is sent to.
        return Http::setHandler(new StreamHandler)
            ->withOptions([
                'stream' => true,
                'verify' => false,
                'proxy' => '',
                'decode_content' => false,
                'stream_context' => ['ssl' => ['peer_fingerprint' => ['sha256' => strtolower(str_replace(':', '', (string) $this->config['fingerprint']))]]],
            ])
            ->withHeaders(['Authorization' => 'PBSAPIToken='.$this->config['username'].':'.$this->config['password']])
            ->withoutRedirecting()
            ->connectTimeout(10)
            ->timeout(60)
            ->get("https://{$host}:{$this->config['port']}/api2/json/admin/datastore/{$this->config['datastore']}/{$path}", $query + ($namespace === '' ? [] : ['ns' => $namespace]))
            ->throw();
    }

    /** The header of one file in a tar archive (ustar, GNU's form for 8 GiB and more). */
    private function header(string $name, int $size): string
    {
        $header = pack('a100a8a8a8', $name, '0000644', '0000000', '0000000')
            .($size < 8 ** 11 ? sprintf('%011o', $size)."\0" : "\x80\0\0\0".pack('J', $size))
            .sprintf('%011o', $this->time)."\0"
            .'        0'.str_repeat("\0", 100)."ustar\00000".str_repeat("\0", 64 + 183);

        return substr_replace($header, sprintf('%06o', array_sum(unpack('C*', $header) ?: []))."\0 ", 148, 8);
    }
}

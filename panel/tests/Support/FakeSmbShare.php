<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Backups\SmbShare;
use RuntimeException;

/** Shares of one file server in memory: the tests have no libsmbclient (docs/adr/0084). */
final class FakeSmbShare extends SmbShare
{
    /** @var array<string, string> */
    public static array $files = [];

    public static bool $installed = true;

    public static int $room = PHP_INT_MAX;

    /** @param  array<string, mixed>  $config */
    public function __construct(private readonly array $config)
    {
        parent::__construct($config);
    }

    public static function reset(): void
    {
        [self::$files, self::$installed, self::$room] = [[], true, PHP_INT_MAX];
    }

    public static function supported(): bool
    {
        return self::$installed;
    }

    public function size(string $name): ?int
    {
        $path = $this->at($name);

        return isset(self::$files[$path]) ? strlen(self::$files[$path]) : null;
    }

    public function read(string $name, int $offset, int $length): string
    {
        return substr(self::$files[$this->at($name)] ?? throw new RuntimeException('The share or the folder does not exist.'), $offset, $length);
    }

    public function write(string $name, int $offset, $stream): void
    {
        $bytes = (string) stream_get_contents($stream);
        $path = $this->at($name);

        if ($offset + strlen($bytes) > self::$room) {
            self::$files[$path] = substr($bytes, 0, 1);

            throw new RuntimeException('The share is full.');
        }

        self::$files[$path] = $offset === 0 ? $bytes : substr_replace(self::$files[$path] ?? '', $bytes, $offset, strlen($bytes));
    }

    public function delete(string $name): void
    {
        unset(self::$files[$this->at($name)]);
    }

    private function at(string $name): string
    {
        if (($this->config['password'] ?? '') !== 'share-secret') {
            throw new RuntimeException('The file server refused the account or the access.');
        }

        return implode('/', array_filter([$this->config['host'], $this->config['share'], $this->config['base'] ?? '', $name]));
    }
}

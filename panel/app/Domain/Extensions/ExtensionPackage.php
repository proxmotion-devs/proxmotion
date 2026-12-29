<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

/** A package whose files are the listed ones, and whose signature fits when it has one. Whether it is trusted is another question. */
final readonly class ExtensionPackage
{
    /**
     * @param  array<string, string>  $files  contents by path
     * @param  string  $publicKey  '' for one without a signature
     * @param  string  $digest  SHA-256 of the list, which names every file
     */
    public function __construct(
        public ExtensionManifest $manifest,
        public string $publicKey,
        public string $digest,
        public string $list,
        public ?string $signature,
        public array $files,
    ) {}

    /** @return array<string, string> the files that describe the others */
    public function head(): array
    {
        return [ExtensionPackages::LIST => $this->list, ...($this->signature === null ? [] : [ExtensionPackages::SIGNATURE => $this->signature])];
    }

    /** What people compare: the SHA-256 of the publisher's public key, or null without one. */
    public function fingerprint(): ?string
    {
        return self::fingerprintOf($this->publicKey);
    }

    public static function fingerprintOf(string $publicKey): ?string
    {
        return $publicKey === '' ? null : hash('sha256', (string) base64_decode($publicKey, true));
    }

    public function size(): int
    {
        return array_sum(array_map(strlen(...), $this->files));
    }

    /** @return list<string> */
    public function languages(): array
    {
        $languages = ['en'];
        foreach (array_keys($this->files) as $file) {
            if (preg_match('~\Alang/([a-z]{2})\.json\z~', $file, $match) === 1) {
                $languages[] = $match[1];
            }
        }

        return array_values(array_unique($languages));
    }
}

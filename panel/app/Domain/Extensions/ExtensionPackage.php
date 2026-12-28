<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

/** A package whose signature and files are right. Whether its publisher is trusted is another question. */
final readonly class ExtensionPackage
{
    /**
     * @param  array<string, string>  $files  contents by path
     * @param  string  $digest  SHA-256 of the signed list, which names every file
     */
    public function __construct(
        public ExtensionManifest $manifest,
        public string $publicKey,
        public string $digest,
        public string $list,
        public string $signature,
        public array $files,
    ) {}

    /** What people compare: the SHA-256 of the publisher's public key. */
    public function fingerprint(): string
    {
        return hash('sha256', (string) base64_decode($this->publicKey, true));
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

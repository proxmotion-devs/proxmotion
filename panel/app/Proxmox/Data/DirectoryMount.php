<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/** A mount from /disks/directory. The path identifies it even without a device. */
final readonly class DirectoryMount
{
    public function __construct(
        public string $path,
        public ?string $device,
        public ?string $filesystem,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $text = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        return new self(
            path: rtrim($text($data['path'] ?? null) ?? '', '/'),
            device: $text($data['device'] ?? null),
            filesystem: $text($data['type'] ?? null),
        );
    }
}

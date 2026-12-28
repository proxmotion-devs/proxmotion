<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/** A volume group and its physical volumes from /disks/lvm. */
final readonly class VolumeGroupInfo
{
    /** @param  list<string>  $devices */
    public function __construct(
        public string $name,
        public array $devices,
        public ?int $sizeBytes,
        public ?int $usedBytes,
        public ?int $volumes,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $size = is_numeric($data['size'] ?? null) ? (int) $data['size'] : null;
        $free = is_numeric($data['free'] ?? null) ? (int) $data['free'] : null;
        $devices = [];

        foreach (is_array($data['children'] ?? null) ? $data['children'] : [] as $volume) {
            if (is_array($volume) && is_string($volume['name'] ?? null) && $volume['name'] !== '') {
                $devices[] = $volume['name'];
            }
        }

        return new self(
            name: is_string($data['name'] ?? null) ? $data['name'] : '',
            devices: $devices,
            sizeBytes: $size,
            usedBytes: $size !== null && $free !== null && $free <= $size ? $size - $free : null,
            volumes: is_numeric($data['lvcount'] ?? null) ? (int) $data['lvcount'] : null,
        );
    }
}

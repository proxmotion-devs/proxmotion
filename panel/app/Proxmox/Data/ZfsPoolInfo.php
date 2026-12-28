<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * One pool of GET /nodes/{node}/disks/zfs (docs/adr/0047).
 */
final readonly class ZfsPoolInfo
{
    public function __construct(
        public string $name,
        /** zpool's health: ONLINE, DEGRADED, FAULTED, OFFLINE, UNAVAIL, REMOVED, SUSPENDED. */
        public string $health,
        public ?int $sizeBytes,
        public ?int $usedBytes,
        public ?int $fragmentation,
        public ?float $deduplication,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: is_string($data['name'] ?? null) ? $data['name'] : '',
            health: strtoupper((string) ($data['health'] ?? 'UNKNOWN')),
            sizeBytes: is_numeric($data['size'] ?? null) ? (int) $data['size'] : null,
            usedBytes: is_numeric($data['alloc'] ?? null) ? (int) $data['alloc'] : null,
            fragmentation: is_numeric($data['frag'] ?? null) ? (int) $data['frag'] : null,
            deduplication: is_numeric($data['dedup'] ?? null) ? (float) $data['dedup'] : null,
        );
    }
}

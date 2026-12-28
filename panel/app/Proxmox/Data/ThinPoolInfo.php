<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * One LVM thin pool of GET /nodes/{node}/disks/lvmthin (docs/adr/0047).
 */
final readonly class ThinPoolInfo
{
    public function __construct(
        public string $name,
        public string $volumeGroup,
        public ?int $metadataUsedBytes,
        public ?int $metadataTotalBytes,
        public ?int $sizeBytes,
        public ?int $usedBytes,
        public ?string $state,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: is_string($data['lv'] ?? null) ? $data['lv'] : '',
            volumeGroup: is_string($data['vg'] ?? null) ? $data['vg'] : '',
            metadataUsedBytes: is_numeric($data['metadata_used'] ?? null) ? (int) $data['metadata_used'] : null,
            metadataTotalBytes: is_numeric($data['metadata_size'] ?? null) ? (int) $data['metadata_size'] : null,
            sizeBytes: is_numeric($data['lv_size'] ?? null) ? (int) $data['lv_size'] : null,
            usedBytes: is_numeric($data['used'] ?? null) ? (int) $data['used'] : null,
            state: is_string($data['lv_state'] ?? null) && $data['lv_state'] !== '' ? $data['lv_state'] : null,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

use SensitiveParameter;

final readonly class SanSessionInfo
{
    public function __construct(
        public string $target,
        public string $portal,
        public string $state,
        public ?string $storage,
        public ?int $lunCount,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(#[SensitiveParameter] array $data): self
    {
        $devices = $data['devices'] ?? null;
        $state = $data['state'] ?? null;

        return new self(
            target: SanLunInfo::identity($data['target'] ?? null),
            portal: SanLunInfo::identity($data['portal'] ?? null),
            state: in_array($state, ['logged-in', 'recovering', 'failed', 'not-connected'], true) ? $state : 'unknown',
            storage: SanLunInfo::text($data['used-by-storage'] ?? null),
            lunCount: is_array($devices) && array_is_list($devices) ? count($devices) : null,
        );
    }
}

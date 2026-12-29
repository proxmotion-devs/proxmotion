<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/** One job of GET /cluster/backup (docs/adr/0111). */
final readonly class BackupJobConfig
{
    /** @param  array<string, string>  $options  every scalar option as Proxmox names it, vmid included */
    public function __construct(
        public string $id,
        public ?string $comment,
        public ?string $schedule,
        public bool $enabled,
        public ?int $nextRun,
        public array $options,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $options = [];
        foreach ($data as $key => $value) {
            if (is_scalar($value) && (string) $value !== '') {
                $options[$key] = (string) $value;
            }
        }

        return new self(
            id: $options['id'],
            comment: $options['comment'] ?? null,
            schedule: $options['schedule'] ?? null,
            enabled: ($options['enabled'] ?? '1') !== '0',
            nextRun: is_numeric($options['next-run'] ?? null) ? (int) $options['next-run'] : null,
            options: $options,
        );
    }
}

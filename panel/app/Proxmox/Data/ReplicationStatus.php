<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/** One job of GET /nodes/{node}/replication, with its state on the source node (docs/adr/0111). */
final readonly class ReplicationStatus
{
    public function __construct(
        public string $id,
        public int $vmid,
        public ?string $target,
        public ?string $schedule,
        public ?string $comment,
        public bool $enabled,
        /** Unix time the last successful copy started. */
        public ?int $lastSync,
        public ?int $lastTry,
        /** Null: as soon as possible. */
        public ?int $nextSync,
        public int $failures,
        public ?int $duration,
        public ?string $error,
        public bool $running,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $string = fn (string $key): ?string => is_scalar($data[$key] ?? null) && (string) $data[$key] !== '' ? (string) $data[$key] : null;
        // 0: never. 1: at once.
        $time = fn (string $key): ?int => is_numeric($data[$key] ?? null) && (int) $data[$key] > 1 ? (int) $data[$key] : null;

        return new self(
            id: (string) $string('id'),
            vmid: is_numeric($data['guest'] ?? null) ? (int) $data['guest'] : 0,
            target: $string('target'),
            // Proxmox's default when the job names none.
            schedule: $string('schedule') ?? '*/15',
            comment: $string('comment'),
            enabled: empty($data['disable']),
            lastSync: $time('last_sync'),
            lastTry: $time('last_try'),
            nextSync: $time('next_sync'),
            failures: is_numeric($data['fail_count'] ?? null) ? (int) $data['fail_count'] : 0,
            duration: is_numeric($data['duration'] ?? null) ? (int) round((float) $data['duration']) : null,
            error: $string('error'),
            running: ! empty($data['pid']),
        );
    }
}

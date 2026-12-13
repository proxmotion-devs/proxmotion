<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * One entry of GET /cluster/tasks: the cluster's recent tasks, running ones
 * without an end or a status (docs/adr/0059).
 */
final readonly class ClusterTask
{
    public function __construct(
        public string $upid,
        public string $node,
        public string $type,
        /** What it worked on, a VMID for guest tasks. */
        public ?string $id,
        public ?string $user,
        public int $startTime,
        public ?int $endTime,
        /** "OK", a warning or an error message; null while it runs. */
        public ?string $status,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $string = fn (string $key) => is_scalar($data[$key] ?? null) && (string) $data[$key] !== '' ? (string) $data[$key] : null;

        return new self(
            upid: (string) ($data['upid'] ?? ''),
            node: (string) ($data['node'] ?? ''),
            type: (string) ($data['type'] ?? ''),
            id: $string('id'),
            user: $string('user'),
            startTime: is_numeric($data['starttime'] ?? null) ? (int) $data['starttime'] : 0,
            endTime: is_numeric($data['endtime'] ?? null) ? (int) $data['endtime'] : null,
            status: $string('status'),
        );
    }

    public function isRunning(): bool
    {
        return $this->endTime === null && $this->status === null;
    }

    public function failed(): bool
    {
        return $this->status !== null && $this->status !== 'OK' && ! str_starts_with($this->status, 'WARNINGS');
    }
}

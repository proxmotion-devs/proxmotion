<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * One entry of GET /nodes/{node}/rrddata: averages over its interval, network
 * in bytes per second. Intervals without data have no figures (docs/adr/0059).
 */
final readonly class NodeRrdPoint
{
    public function __construct(
        public int $time,
        /** Share of all its CPU threads, 0–1. */
        public ?float $cpu,
        /** Share of CPU time spent waiting for I/O, 0–1. */
        public ?float $ioWait,
        public ?float $loadAverage,
        public ?float $memoryUsedBytes,
        public ?float $memoryTotalBytes,
        public ?float $netIn,
        public ?float $netOut,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $float = fn (string $key) => is_numeric($data[$key] ?? null) ? (float) $data[$key] : null;

        return new self(
            time: is_numeric($data['time'] ?? null) ? (int) $data['time'] : 0,
            cpu: $float('cpu'),
            ioWait: $float('iowait'),
            loadAverage: $float('loadavg'),
            memoryUsedBytes: $float('memused'),
            memoryTotalBytes: $float('memtotal'),
            netIn: $float('netin'),
            netOut: $float('netout'),
        );
    }
}

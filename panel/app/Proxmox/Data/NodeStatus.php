<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * GET /nodes/{node}/status (Sys.Audit on the node): what the host is doing
 * right now (docs/adr/0059).
 */
final readonly class NodeStatus
{
    /**
     * @param  list<float>  $loadAverage  over 1, 5 and 15 minutes
     * @param  float|null  $cpuMhz  the clock of one CPU thread, as Linux reports it
     */
    public function __construct(
        /** Share of all its CPU threads, 0–1. */
        public ?float $cpu,
        /** Share of CPU time spent waiting for I/O, 0–1. */
        public ?float $ioWait,
        public array $loadAverage,
        public ?int $cpus,
        public ?int $memoryUsedBytes,
        public ?int $memoryTotalBytes,
        /** Memory KSM saves by sharing identical pages. */
        public ?int $ksmSharedBytes,
        public ?int $uptime,
        public ?float $cpuMhz = null,
        public ?string $cpuModel = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $float = fn (mixed $value) => is_numeric($value) ? (float) $value : null;
        $int = fn (mixed $value) => is_numeric($value) ? (int) $value : null;
        $memory = is_array($data['memory'] ?? null) ? $data['memory'] : [];
        $ksm = is_array($data['ksm'] ?? null) ? $data['ksm'] : [];
        $cpuInfo = is_array($data['cpuinfo'] ?? null) ? $data['cpuinfo'] : [];
        $load = is_array($data['loadavg'] ?? null) ? $data['loadavg'] : [];

        return new self(
            cpu: $float($data['cpu'] ?? null),
            ioWait: $float($data['wait'] ?? null),
            loadAverage: array_values(array_map(fn (mixed $value): float => (float) $value, array_filter($load, is_numeric(...)))),
            cpus: $int($cpuInfo['cpus'] ?? null),
            memoryUsedBytes: $int($memory['used'] ?? null),
            memoryTotalBytes: $int($memory['total'] ?? null),
            ksmSharedBytes: $int($ksm['shared'] ?? null),
            uptime: $int($data['uptime'] ?? null),
            cpuMhz: $float($cpuInfo['mhz'] ?? null),
            cpuModel: is_string($cpuInfo['model'] ?? null) && $cpuInfo['model'] !== '' ? $cpuInfo['model'] : null,
        );
    }
}

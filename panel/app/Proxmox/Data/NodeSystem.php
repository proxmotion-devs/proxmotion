<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * What GET /nodes/{node}/status says about the host itself: its versions, how
 * it was started and its processor (Sys.Audit on the node, docs/adr/0098).
 */
final readonly class NodeSystem
{
    public function __construct(
        /** The version of the package pve-manager, e.g. 9.3.1. */
        public ?string $manager,
        /** The kernel that runs now, e.g. 7.0.14-34-pve. */
        public ?string $kernel,
        /** As `uname -m` says it, e.g. x86_64. */
        public ?string $architecture,
        /** efi or legacy-bios, as Proxmox reports it for the current start; null when it does not. */
        public ?string $bootMode,
        /** Only known for a start through EFI. */
        public ?bool $secureBoot,
        public ?string $cpuModel,
        public ?int $sockets,
        /** Physical cores of all sockets together. */
        public ?int $cores,
        public ?int $threads,
        public ?int $uptime,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $text = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 120) : null;
        $count = fn (mixed $value): ?int => is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        $kernel = is_array($data['current-kernel'] ?? null) ? $data['current-kernel'] : [];
        $boot = is_array($data['boot-info'] ?? null) ? $data['boot-info'] : [];
        $cpu = is_array($data['cpuinfo'] ?? null) ? $data['cpuinfo'] : [];
        $mode = in_array($boot['mode'] ?? null, ['efi', 'legacy-bios'], true) ? $boot['mode'] : null;

        return new self(
            manager: preg_match('#^pve-manager/([^/\s]+)#', (string) $text($data['pveversion'] ?? null), $match) === 1 ? $match[1] : null,
            kernel: $text($kernel['release'] ?? null),
            architecture: $text($kernel['machine'] ?? null),
            bootMode: $mode,
            secureBoot: $mode === 'efi' && isset($boot['secureboot']) ? (bool) $boot['secureboot'] : null,
            cpuModel: $text($cpu['model'] ?? null),
            sockets: $count($cpu['sockets'] ?? null),
            cores: $count($cpu['cores'] ?? null),
            threads: $count($cpu['cpus'] ?? null),
            uptime: $count($data['uptime'] ?? null),
        );
    }
}

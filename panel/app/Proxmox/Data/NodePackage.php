<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * One package of GET /nodes/{node}/apt/versions: the Proxmox packages of a
 * node and its installed kernels (Sys.Audit on the node, docs/adr/0098).
 */
final readonly class NodePackage
{
    public function __construct(
        public string $name,
        public bool $isInstalled,
        /** Null when it is not installed. */
        public ?string $installed,
        /** The version the node's repositories offered at their last refresh. */
        public ?string $offered,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $text = fn (mixed $value): ?string => is_string($value) && $value !== '' ? mb_substr($value, 0, 120) : null;
        $isInstalled = ($data['CurrentState'] ?? null) === 'Installed';

        return new self(
            name: (string) $text($data['Package'] ?? null),
            isInstalled: $isInstalled,
            // Proxmox names the installed version "OldVersion" and the newest one "Version".
            installed: $isInstalled ? $text($data['OldVersion'] ?? null) : null,
            offered: $text($data['Version'] ?? null),
        );
    }

    /** The release `uname -r` shows for a kernel package, e.g. 7.0.14-34-pve; null for other packages. */
    public function kernelRelease(): ?string
    {
        return preg_match('/^(?:proxmox|pve)-kernel-(\d+\.\d+\.\d+-\d+-pve)(?:-signed)?$/', $this->name, $match) === 1 ? $match[1] : null;
    }
}

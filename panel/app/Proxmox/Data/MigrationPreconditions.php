<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * What GET /nodes/{node}/qemu/{vmid}/migrate reports before a VM moves to
 * another node of its cluster (docs/adr/0037 §2).
 *
 * `allowed_nodes` is what decides: Proxmox VE 9.3 also lists allowed nodes
 * in `not_allowed_nodes`, with an empty entry (verified 2026-12-06), so an
 * entry there only gives the reasons for a node missing from `allowed_nodes`.
 */
final readonly class MigrationPreconditions
{
    /**
     * @param  list<string>  $localResources  PCI, USB and other devices that keep the VM on its node
     * @param  array<string, list<string>>  $notAllowedNodes  per node: the storages it lacks
     * @param  list<string>|null  $allowedNodes  the nodes Proxmox allows, null when it did not say
     */
    public function __construct(
        public bool $running,
        public array $localResources,
        public array $notAllowedNodes,
        public ?array $allowedNodes = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $notAllowed = [];

        foreach (is_array($data['not_allowed_nodes'] ?? null) ? $data['not_allowed_nodes'] : [] as $node => $reasons) {
            $storages = is_array($reasons) && is_array($reasons['unavailable_storages'] ?? null) ? $reasons['unavailable_storages'] : [];
            $notAllowed[(string) $node] = array_values(array_map(strval(...), array_filter($storages, is_scalar(...))));
        }

        $allowed = is_array($data['allowed_nodes'] ?? null)
            ? array_values(array_map(strval(...), array_filter($data['allowed_nodes'], is_scalar(...))))
            : null;

        return new self(
            running: (bool) ($data['running'] ?? false),
            localResources: array_values(array_map(strval(...), array_filter(is_array($data['local_resources'] ?? null) ? $data['local_resources'] : [], is_scalar(...)))),
            notAllowedNodes: $notAllowed,
            allowedNodes: $allowed,
        );
    }

    /**
     * Why Proxmox will not move the VM to $node, or null: an English
     * translation key and its replacements.
     *
     * Proxmox checks the VM's storages without the migration's
     * `targetstorage`: with $disksMapped (every local disk is copied to a
     * storage of the target) a storage the target lacks refuses nothing
     * (verified 2026-12-07, a ZFS disk moved to another node's LVM-thin).
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    public function refusal(string $node, bool $disksMapped = false): ?array
    {
        if ($this->localResources !== []) {
            return ['The VM uses local devices (:devices) that keep it on its node.', ['devices' => implode(', ', $this->localResources)]];
        }

        if ($this->allowedNodes !== null && in_array($node, $this->allowedNodes, true)) {
            return null;
        }

        $storages = $this->notAllowedNodes[$node] ?? [];

        if ($disksMapped && $storages !== []) {
            return null;
        }

        if ($this->allowedNodes === null && $storages === []) {
            // Without allowed_nodes only a listed reason refuses the node.
            return null;
        }

        return $storages === []
            ? ['Proxmox does not allow moving the VM to :node.', ['node' => $node]]
            : ['The node :node lacks the storage :storages the VM uses.', ['node' => $node, 'storages' => implode(', ', $storages)]];
    }
}

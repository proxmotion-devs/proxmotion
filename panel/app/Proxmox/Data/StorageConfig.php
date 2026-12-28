<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

use SensitiveParameter;

/**
 * One storage of GET /storage: where its data lives (docs/adr/0047).
 */
final readonly class StorageConfig
{
    /**
     * @param  list<string>  $content
     * @param  list<string>  $nodes
     */
    public function __construct(
        public string $name,
        public string $type,
        /** zfspool: the dataset (e.g. rpool/data); rbd: the Ceph pool. */
        public ?string $pool,
        public ?string $volumeGroup,
        public ?string $thinPool,
        /** Set for Ceph storages of a Ceph cluster Proxmox does not manage. */
        public ?string $monitorHosts,
        /** dir and file storages: where it keeps its files. */
        public ?string $path = null,
        public ?string $server = null,
        public ?string $target = null,
        public ?string $version = null,
        public array $content = [],
        public array $nodes = [],
        public bool $disabled = false,
        public bool $shared = false,
        /** Snapshots as chains of volumes: how LVM and files on it take them (docs/adr/0107). */
        public bool $volumeChains = false,
        /** pbs: the datastore, and its namespace. */
        public ?string $datastore = null,
        public ?string $namespace = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(#[SensitiveParameter] array $data): self
    {
        $text = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        $list = static fn (?string $value): array => array_values(array_filter(
            array_map(trim(...), explode(',', $value ?? '')), static fn (string $item): bool => $item !== '',
        ));
        $type = $text($data['type'] ?? null) ?? 'unknown';
        $target = $version = null;

        if ($type === 'iscsi') {
            $target = $text($data['target'] ?? null);
        } elseif ($type === 'cephfs') {
            $target = $text($data['fs-name'] ?? null);
        } elseif ($type === 'nfs') {
            $target = $text($data['export'] ?? null);
            if (preg_match('/(?:^|,)\s*(?:nfs)?vers=(\d(?:\.\d)?)\s*(?:,|$)/D', $text($data['options'] ?? null) ?? '', $matches)) {
                $version = $matches[1];
            }
        } elseif ($type === 'cifs') {
            $target = $text($data['share'] ?? null);
            $subdir = trim($text($data['subdir'] ?? null) ?? '', '/');
            if ($target !== null && $subdir !== '') {
                $target = rtrim($target, '/').'/'.$subdir;
            }
            $smb = $data['smbversion'] ?? null;
            $version = is_numeric($smb) && preg_match('/^\d(?:\.\d{1,2})?$/D', (string) $smb) ? (string) $smb : null;
        }

        return new self(
            name: (string) $data['storage'],
            type: $type,
            pool: $text($data['pool'] ?? null),
            volumeGroup: $text($data['vgname'] ?? null),
            thinPool: $text($data['thinpool'] ?? null),
            monitorHosts: $text($data['monhost'] ?? null),
            path: $text($data['path'] ?? null),
            server: $text($data['server'] ?? null),
            target: $target,
            version: $version,
            content: $list($text($data['content'] ?? null)),
            nodes: $list($text($data['nodes'] ?? null)),
            shared: in_array($data['shared'] ?? null, [1, '1', true], true),
            volumeChains: in_array($data['snapshot-as-volume-chain'] ?? null, [1, '1', true], true),
            datastore: $text($data['datastore'] ?? null),
            namespace: $text($data['namespace'] ?? null),
            disabled: in_array($data['disable'] ?? null, [1, '1', true], true),
        );
    }

    /**
     * The zpool a ZFS storage's dataset lives in.
     */
    public function zpool(): ?string
    {
        return $this->type === 'zfspool' && $this->pool !== null ? explode('/', $this->pool)[0] : null;
    }

    /**
     * A Ceph storage of the Ceph cluster Proxmox manages itself (pveceph).
     */
    public function usesManagedCeph(): bool
    {
        return in_array($this->type, ['rbd', 'cephfs'], true) && $this->monitorHosts === null;
    }
}

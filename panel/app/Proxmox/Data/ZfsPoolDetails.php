<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

use App\Proxmox\Exceptions\ProxmoxException;

/**
 * @phpstan-type Vdev array{depth: int, name: string, state: string|null, read: int|null, write: int|null, cksum: int|null, disk: bool}
 */
final readonly class ZfsPoolDetails
{
    /**
     * @param  list<string>  $devices
     * @param  list<Vdev>  $vdevs
     */
    private function __construct(
        public array $devices,
        public array $vdevs,
        public ?string $scan,
        public ?string $errors,
        public ?string $firstFault,
        public int $faults,
    ) {}

    public static function fromArray(mixed $data): self
    {
        if (! is_array($data) || ! is_array($data['children'] ?? null)) {
            throw new ProxmoxException('Incomplete ZFS pool details.');
        }

        $devices = $vdevs = [];
        $firstFault = null;
        $faults = 0;
        foreach (self::walk($data['children'], 0) as $vdev) {
            // Keep mapping and counting disks beyond the display limit.
            if (count($vdevs) < 256) {
                $vdevs[] = $vdev;
            }
            if ($vdev['disk']) {
                $devices[] = $vdev['name'];
                if ($vdev['read'] > 0 || $vdev['write'] > 0 || $vdev['cksum'] > 0) {
                    $firstFault ??= $vdev['name'];
                    $faults++;
                }
            }
        }

        return new self(
            $devices,
            $vdevs,
            is_string($data['scan'] ?? null) ? mb_substr(trim($data['scan']), 0, 2048) : null,
            is_string($data['errors'] ?? null) ? mb_substr(trim($data['errors']), 0, 1024) : null,
            $firstFault,
            $faults,
        );
    }

    /**
     * @param  array<mixed>  $children
     * @return iterable<Vdev>
     */
    private static function walk(array $children, int $depth): iterable
    {
        foreach ($children as $child) {
            if (! is_array($child) || ! is_string($child['name'] ?? null) || $child['name'] === '') {
                throw new ProxmoxException('Incomplete ZFS device.');
            }

            $disk = (int) ($child['leaf'] ?? 0) === 1;
            yield [
                'depth' => $depth,
                'name' => $child['name'],
                'state' => is_string($child['state'] ?? null) ? $child['state'] : null,
                'read' => self::counter($child['read'] ?? null),
                'write' => self::counter($child['write'] ?? null),
                'cksum' => self::counter($child['cksum'] ?? null),
                'disk' => $disk,
            ];

            if (! $disk && is_array($child['children'] ?? null)) {
                yield from self::walk($child['children'], $depth + 1);
            }
        }
    }

    private static function counter(mixed $value): ?int
    {
        return is_numeric($value) && $value >= 0 ? (int) $value : null;
    }
}

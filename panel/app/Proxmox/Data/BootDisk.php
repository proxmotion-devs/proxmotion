<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * The disk a VM boots from, read from its config (GET .../qemu/{vmid}/config).
 */
final readonly class BootDisk
{
    private const DISK_KEYS = ['scsi0', 'virtio0', 'sata0', 'ide0'];

    public function __construct(
        /** The config key, e.g. "scsi0". */
        public string $key,
        public int $sizeMib,
        public ?string $storage = null,
    ) {}

    /**
     * The first disk of the boot order (then scsi0, virtio0, sata0, ide0) that
     * is not a CD-ROM and has a size, or null if there is none.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): ?self
    {
        $candidates = self::DISK_KEYS;

        if (is_string($config['boot'] ?? null) && preg_match('/order=([^,]+)/', $config['boot'], $match) === 1) {
            $candidates = [...explode(';', $match[1]), ...$candidates];
        }

        foreach ($candidates as $key) {
            $value = $config[$key] ?? null;

            if (is_string($value) && ! str_contains($value, 'media=cdrom') && ($sizeMib = self::sizeMib($value)) !== null) {
                $storage = preg_match('/^([^:,]+):/', $value, $store) === 1 ? $store[1] : null;

                return new self($key, $sizeMib, $storage);
            }
        }

        return null;
    }

    /**
     * Size in MiB parsed from a Proxmox disk config value's `size=...` option, or null.
     */
    public static function sizeMib(string $value): ?int
    {
        return preg_match('/size=([\d.]+)([KMGT]?)/', $value, $size) === 1
            ? self::toMib((float) $size[1], $size[2])
            : null;
    }

    private static function toMib(float $value, string $unit): int
    {
        return (int) round(match ($unit) {
            'K' => $value / 1024,
            'G' => $value * 1024,
            'T' => $value * 1024 * 1024,
            'M' => $value,
            default => $value / 1024 / 1024, // bytes
        });
    }
}

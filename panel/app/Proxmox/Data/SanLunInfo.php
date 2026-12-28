<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

use App\Proxmox\Exceptions\ProxmoxException;
use SensitiveParameter;

/**
 * One LUN of GET /nodes/{node}/san/luns (Proxmox VE 9.3, docs/adr/0105).
 *
 * The process that uses a LUN is never kept, only that something does.
 *
 * @phpstan-type SanPath array{device?: string, address?: string, 'host-wwpn'?: string, 'target-wwpn'?: string, state?: string, 'checker-state'?: string, 'ana-state'?: string}
 */
final readonly class SanLunInfo
{
    private const array PATH_KEYS = ['device', 'address', 'host-wwpn', 'target-wwpn', 'state', 'checker-state', 'ana-state'];

    /** @param  list<SanPath>  $paths */
    public function __construct(
        public string $wwid,
        public string $devpath,
        public string $usage,
        public string $multipath,
        public bool $inUse,
        public ?string $transport,
        public ?string $vendor,
        public ?string $model,
        public ?string $serial,
        public ?int $sizeBytes,
        public ?string $alias,
        public ?string $detail,
        public ?string $volumeGroup,
        public ?string $storage,
        /** iSCSI target or NVMe subsystem, with the number of the LUN or namespace. */
        public ?string $target,
        public ?int $unit,
        public ?int $active,
        public ?int $expected,
        public ?int $total,
        public array $paths,
        public ?string $state,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(#[SensitiveParameter] array $data): self
    {
        $text = static fn (string $key): ?string => self::text($data[$key] ?? null);
        $paths = [];
        foreach (is_array($data['path-list'] ?? null) ? array_slice($data['path-list'], 0, 64) : [] as $entry) {
            $path = [];
            foreach (self::PATH_KEYS as $key) {
                if (is_array($entry) && ($value = self::text($entry[$key] ?? null)) !== null) {
                    $path[$key] = $value;
                }
            }
            if ($path !== []) {
                $paths[] = $path;
            }
        }

        $usage = in_array($data['usage'] ?? null, ['unused', 'lvm', 'other'], true) ? $data['usage'] : 'unknown';
        $process = isset($data['used-by-process']) || isset($data['used-by-guest']);
        $storage = $text('used-by-storage');

        return new self(
            wwid: self::identity($data['wwid'] ?? null),
            devpath: self::identity($data['devpath'] ?? null),
            usage: $usage,
            multipath: in_array($data['multipath'] ?? null, ['none', 'pending', 'storage', 'manual', 'unmanaged', 'native'], true) ? $data['multipath'] : 'unknown',
            inUse: in_array($usage, ['lvm', 'other'], true) || $process || $storage !== null,
            transport: $text('transport'),
            vendor: $text('vendor'),
            model: $text('model'),
            serial: $text('serial'),
            sizeBytes: self::number($data['size'] ?? null),
            alias: $text('name'),
            detail: $process ? null : $text('detail'),
            volumeGroup: $text('vgname'),
            storage: $storage,
            target: $text('iscsi-target') ?? $text('nvme-subsystem'),
            unit: self::number($data['iscsi-lun'] ?? $data['nvme-nsid'] ?? null, 4294967295),
            active: self::number($data['paths-active'] ?? null, 65535),
            expected: self::number($data['paths-expected'] ?? null, 65535),
            total: self::number($data['paths-total'] ?? null, 65535),
            paths: $paths,
            state: in_array($data['state'] ?? null, ['optimal', 'degraded', 'failed'], true) ? $data['state'] : null,
        );
    }

    /** What names a row. Without it the answer is not usable. */
    public static function identity(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 255) {
            throw new ProxmoxException('Invalid SAN identifier.');
        }

        return trim($value);
    }

    public static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 255) : null;
    }

    private static function number(mixed $value, int $max = PHP_INT_MAX): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]);

        return $number === false ? null : $number;
    }
}

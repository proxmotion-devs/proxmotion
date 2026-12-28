<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Settings\PanelSettings;
use App\Enums\NodePoolKind;
use App\Enums\StorageHealth;
use App\Models\NodePool;
use App\Models\SanLun;
use App\Models\Storage;
use DateTimeImmutable;

/**
 * Judges the health of a storage or a physical disk from what the sync read
 * (docs/adr/0047). Problems are English keys with their placeholders, so the
 * panel and mails show them in the reader's language.
 *
 * @phpstan-import-type HealthProblem from Storage
 */
final readonly class StorageHealthCheck
{
    /** zpool states that still serve data, with less redundancy. */
    private const array ZFS_DEGRADED = ['DEGRADED'];

    /**
     * Models of disks a hypervisor emulates (Proxmox writes spaces as underscores):
     * their SMART result says nothing about the hardware under them.
     */
    private const string VIRTUAL_DISK_MODELS = '/^(QEMU[ _]HARDDISK|VBOX[ _]HARDDISK|Virtual[ _]disk|VMware[ _]Virtual|Msft[ _]Virtual[ _]Disk)/i';

    /** Per cent points a level stays below its threshold once reached, so values around it do not flap. */
    public const int HYSTERESIS_POINTS = 2;

    /**
     * @param  int  $lifeWarningPercent  rated life left at or below which a disk is a warning
     * @param  int  $lifeCriticalPercent  … and critical
     */
    public function __construct(
        private int $warningPercent,
        private int $criticalPercent,
        private int $lifeWarningPercent = 20,
        private int $lifeCriticalPercent = 10,
        private int $temperatureWarning = 60,
        private int $temperatureCritical = 70,
    ) {}

    public static function fromSettings(): self
    {
        return new self(
            (int) PanelSettings::get('storage_warning_percent'),
            (int) PanelSettings::get('storage_critical_percent'),
            (int) PanelSettings::get('disk_life_warning_percent'),
            (int) PanelSettings::get('disk_life_critical_percent'),
            (int) PanelSettings::get('disk_temperature_warning'),
            (int) PanelSettings::get('disk_temperature_critical'),
        );
    }

    /**
     * @param  string|null  $zfsState  the state of its zpool, when it is a ZFS storage
     * @param  string|null  $cephHealth  the Ceph cluster's health, when it is a Ceph storage Proxmox manages
     * @param  StorageHealth  $previous  its health at the previous sync, for the hysteresis of the thresholds
     * @param  bool  $inUse  whether the panel puts server disks or backups on it: how full or
     *                       reachable a storage it does not use is none of its business
     * @return array{0: StorageHealth, 1: list<HealthProblem>}
     */
    public function storage(
        bool $available,
        ?int $usedBytes,
        ?int $totalBytes,
        ?string $zfsState = null,
        ?int $metadataUsedBytes = null,
        ?int $metadataTotalBytes = null,
        ?string $cephHealth = null,
        StorageHealth $previous = StorageHealth::Ok,
        bool $inUse = true,
    ): array {
        $problems = [];

        if (! $available && $inUse) {
            $problems[] = self::problem(StorageHealth::Critical, 'Proxmox reports this storage as not available.');
        }

        if ($inUse && ($percent = self::percent($usedBytes, $totalBytes)) !== null && ($health = $this->level($percent, $previous)) !== StorageHealth::Ok) {
            $problems[] = self::problem($health, ':percent% of its space is used.', ['percent' => $percent]);
        }

        if ($zfsState !== null && $zfsState !== 'ONLINE') {
            $health = in_array($zfsState, self::ZFS_DEGRADED, true) ? StorageHealth::Warning : StorageHealth::Critical;
            $problems[] = self::problem($health, 'Its ZFS pool is :state.', ['state' => $zfsState]);
        }

        if ($inUse && ($percent = self::percent($metadataUsedBytes, $metadataTotalBytes)) !== null && ($health = $this->level($percent, $previous)) !== StorageHealth::Ok) {
            // A thin pool whose metadata is full can no longer write, whatever space is left.
            $problems[] = self::problem($health, ':percent% of its thin pool metadata is used.', ['percent' => $percent]);
        }

        if ($cephHealth !== null && ($health = self::ceph($cephHealth)) !== StorageHealth::Ok) {
            $problems[] = self::problem($health, 'Ceph reports :status.', ['status' => $cephHealth]);
        }

        return [self::worstOf($problems), $problems];
    }

    /** @return array{0: StorageHealth, 1: list<HealthProblem>} */
    public function networkOutage(bool $confirmed, bool $backups, bool $disks): array
    {
        if (! $confirmed) {
            return [StorageHealth::Unknown, []];
        }

        $level = $backups || $disks ? StorageHealth::Critical : StorageHealth::Warning;

        return [$level, [self::problem($level, 'The node cannot reach this network storage.')]];
    }

    /**
     * One LUN as one node reaches it (docs/adr/0105).
     *
     * @return array{0: StorageHealth, 1: list<HealthProblem>}
     */
    public function lun(SanLun $lun): array
    {
        if (! $lun->is_present) {
            return [StorageHealth::Warning, [$lun->expected_by === null
                ? self::problem(StorageHealth::Warning, 'Proxmox no longer reports this LUN.')
                : self::problem(StorageHealth::Warning, 'The node does not see the LUN of the shared storage :storage.', ['storage' => $lun->expected_by])]];
        }

        if ($lun->state === 'failed' || $lun->paths_active === 0) {
            $level = $lun->in_use ? StorageHealth::Critical : StorageHealth::Warning;

            return [$level, [self::problem($level, 'The node has no working path to this LUN.')]];
        }

        $problems = [];
        $wanted = $lun->wantedPaths();

        if ($lun->paths_active !== null && $wanted !== null && $lun->paths_active < $wanted) {
            $problems[] = self::problem(StorageHealth::Warning, ':active of :expected paths work.', ['active' => $lun->paths_active, 'expected' => $wanted]);
        } elseif ($lun->state === 'degraded') {
            $problems[] = self::problem(StorageHealth::Warning, 'Proxmox reports this LUN as degraded.');
        }

        if ($lun->multipath === 'pending') {
            $problems[] = self::problem(StorageHealth::Warning, 'Its multipath map does not exist yet.');
        } elseif ($lun->multipath === 'none' && $lun->in_use && ($lun->paths_total ?? 0) > 1) {
            $problems[] = self::problem(StorageHealth::Warning, 'It has several paths but no multipath map, so a lost path stops it.');
        }

        return [self::worstOf($problems), $problems];
    }

    /**
     * Pool problems are shown only. A fully allocated volume group is normal.
     *
     * @return array{0: StorageHealth, 1: list<HealthProblem>}
     */
    public function pool(NodePool $pool): array
    {
        if (! $pool->is_present) {
            return [StorageHealth::Warning, [self::problem(StorageHealth::Warning, 'Proxmox no longer reports this pool.')]];
        }

        if (! in_array($pool->kind, [NodePoolKind::LvmThin, NodePoolKind::Zfs], true)) {
            return [StorageHealth::Ok, []];
        }

        $state = $pool->details['state'] ?? null;
        [, $problems] = $this->storage(
            true,
            $pool->used_bytes,
            $pool->size_bytes,
            zfsState: $pool->kind === NodePoolKind::Zfs ? $state : null,
            metadataUsedBytes: $pool->metadata_used_bytes,
            metadataTotalBytes: $pool->metadata_size_bytes,
            previous: $pool->exists && $pool->missing_since === null ? $pool->health : StorageHealth::Ok,
        );

        if ($pool->kind === NodePoolKind::Zfs) {
            $details = $pool->details;
            if (isset($details['first_fault'])) {
                $problems[] = self::problem(StorageHealth::Warning, 'Devices with read, write or checksum errors: :count. First device: :device.', [
                    'count' => $details['faults'] ?? 1, 'device' => $details['first_fault'],
                ]);
            }
            if (preg_match('/^(?:errors:\s*)?(?:[1-9]\d* (?:known )?(?:data )?errors?|permanent errors?|known data errors?)\b/i', $details['errors'] ?? '')) {
                $problems[] = self::problem(StorageHealth::Critical, 'ZFS reports data errors.');
            }
            if (self::scrubOverdue($details['scan'] ?? '')) {
                $problems[] = self::problem(StorageHealth::Warning, 'The last scrub finished more than 35 days ago.');
            }

            return [self::worstOf($problems), $problems];
        }

        if ($state !== null && $state !== 'a') {
            $problems[] = self::problem(StorageHealth::Warning, 'The thin pool is inactive.');
        }

        $known = self::percent($pool->used_bytes, $pool->size_bytes) !== null
            && self::percent($pool->metadata_used_bytes, $pool->metadata_size_bytes) !== null;

        return [self::worstOf($problems, $known ? StorageHealth::Ok : StorageHealth::Unknown), $problems];
    }

    private static function scrubOverdue(string $scan): bool
    {
        // Match a completion line and reject dates PHP would roll into the next month.
        $pattern = '/^\h*scrub repaired .* on (?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) ([A-Z][a-z]{2}) +(\d{1,2}) (\d{2}:\d{2}:\d{2} \d{4})\h*\r?$/m';
        if (! preg_match($pattern, $scan, $parts)) {
            return false;
        }

        $stamp = sprintf('%s %02d %s', $parts[1], $parts[2], $parts[3]);
        $finished = DateTimeImmutable::createFromFormat('!M d H:i:s Y', $stamp);

        return $finished !== false && $finished->format('M d H:i:s Y') === $stamp && $finished < now()->subDays(35)->startOfSecond();
    }

    /**
     * @param  string|null  $smart  smartctl's overall result
     * @param  int|null  $wearout  rated life left in per cent
     * @param  string|null  $model  the disk's model, to tell virtual disks
     * @param  int|null  $temperature  in °C, when SMART gave one
     * @return array{0: StorageHealth, 1: list<HealthProblem>}
     */
    public function disk(?string $smart, ?int $wearout, bool $present = true, StorageHealth $previous = StorageHealth::Ok, ?string $model = null, ?int $temperature = null, ?int $pendingSectors = null): array
    {
        $problems = [];

        if (! $present) {
            $problems[] = self::problem(StorageHealth::Warning, 'Proxmox no longer reports this disk.');
        }

        if ($smart === 'FAILED') {
            $problems[] = self::problem(StorageHealth::Critical, 'SMART reports the disk as failing.');
        }

        // Proxmox's wearout is the rated life left: 98 means 98 % left.
        if ($wearout !== null && $wearout <= $this->lifeWarningPercent) {
            $health = $wearout <= $this->lifeCriticalPercent ? StorageHealth::Critical : StorageHealth::Warning;
            $problems[] = self::problem($health, ':percent% of its rated life is left.', ['percent' => $wearout]);
        }

        if ($temperature !== null) {
            // Like the percentages, a level reached is kept until it cools HYSTERESIS_POINTS degrees below it.
            $critical = $this->temperatureCritical - ($previous === StorageHealth::Critical ? self::HYSTERESIS_POINTS : 0);
            $warning = $this->temperatureWarning - ($previous->rank() >= StorageHealth::Warning->rank() ? self::HYSTERESIS_POINTS : 0);
            $health = match (true) {
                $temperature >= $critical => StorageHealth::Critical,
                $temperature >= $warning => StorageHealth::Warning,
                default => StorageHealth::Ok,
            };

            if ($health !== StorageHealth::Ok) {
                $problems[] = self::problem($health, 'Its temperature is :celsius °C.', ['celsius' => $temperature]);
            }
        }

        // They go back to 0 once the disk rewrote or replaced the sectors.
        if ($pendingSectors !== null && $pendingSectors > 0) {
            $problems[] = self::problem(StorageHealth::Warning, 'It has :count sectors it could not read.', ['count' => $pendingSectors]);
        }

        // RAID controllers give no SMART result, and a virtual disk's "OK" measures nothing.
        $known = $present && self::hasRealSmart($smart, $model);

        return [self::worstOf($problems, $known ? StorageHealth::Ok : StorageHealth::Unknown), $problems];
    }

    /**
     * Whether a disk's SMART result says something about real hardware.
     */
    public static function hasRealSmart(?string $smart, ?string $model): bool
    {
        return in_array($smart, ['PASSED', 'OK', 'FAILED'], true)
            && ($model === null || preg_match(self::VIRTUAL_DISK_MODELS, $model) !== 1);
    }

    public static function ceph(?string $health): StorageHealth
    {
        return match ($health) {
            'HEALTH_OK' => StorageHealth::Ok,
            'HEALTH_WARN' => StorageHealth::Warning,
            'HEALTH_ERR' => StorageHealth::Critical,
            default => StorageHealth::Unknown,
        };
    }

    /**
     * A level already reached is kept until the value drops HYSTERESIS_POINTS below its threshold.
     */
    private function level(int $percent, StorageHealth $previous): StorageHealth
    {
        $critical = $this->criticalPercent - ($previous === StorageHealth::Critical ? self::HYSTERESIS_POINTS : 0);
        $warning = $this->warningPercent - ($previous->rank() >= StorageHealth::Warning->rank() ? self::HYSTERESIS_POINTS : 0);

        return match (true) {
            $percent >= $critical => StorageHealth::Critical,
            $percent >= $warning => StorageHealth::Warning,
            default => StorageHealth::Ok,
        };
    }

    private static function percent(?int $used, ?int $total): ?int
    {
        return $used !== null && $total !== null && $total > 0 ? (int) floor($used * 100 / $total) : null;
    }

    /**
     * @param  array<string, string|int>  $replace
     * @return HealthProblem
     */
    private static function problem(StorageHealth $severity, string $message, array $replace = []): array
    {
        return ['severity' => $severity->value, 'message' => $message, 'replace' => $replace];
    }

    /**
     * @param  list<HealthProblem>  $problems
     */
    private static function worstOf(array $problems, StorageHealth $default = StorageHealth::Ok): StorageHealth
    {
        return StorageHealth::worst(
            array_map(fn (array $problem) => StorageHealth::from($problem['severity']), $problems),
            $default,
        );
    }
}

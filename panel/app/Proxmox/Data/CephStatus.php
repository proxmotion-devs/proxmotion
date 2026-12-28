<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * The health and figures of GET /cluster/ceph/status (docs/adr/0047, 0106).
 */
final readonly class CephStatus
{
    /**
     * @param  list<array{severity: string, message: string}>  $checks
     * @param  list<string>  $codes  Ceph's names of those checks, e.g. OSD_DOWN
     * @param  list<string>  $quorum  the monitors in the quorum
     * @param  array<string, mixed>  $figures
     */
    public function __construct(
        /** HEALTH_OK, HEALTH_WARN or HEALTH_ERR. */
        public string $health,
        public array $checks,
        public array $codes = [],
        public ?string $fsid = null,
        public array $quorum = [],
        /** Without an active manager Ceph's usage figures stand still. */
        public bool $hasManager = false,
        public array $figures = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $health = is_array($data['health'] ?? null) ? $data['health'] : [];
        $checks = $codes = [];

        foreach (is_array($health['checks'] ?? null) ? $health['checks'] : [] as $code => $check) {
            if (! is_array($check) || ($check['muted'] ?? false)) {
                continue;
            }

            $summary = is_array($check['summary'] ?? null) ? $check['summary'] : [];

            $codes[] = (string) $code;
            $checks[] = [
                'severity' => (string) ($check['severity'] ?? 'HEALTH_WARN'),
                'message' => (string) ($summary['message'] ?? $code),
            ];
        }

        $manager = is_array($data['mgrmap'] ?? null) ? $data['mgrmap'] : [];

        return new self(
            strtoupper((string) ($health['status'] ?? 'UNKNOWN')),
            $checks,
            $codes,
            is_string($data['fsid'] ?? null) ? $data['fsid'] : null,
            array_values(array_filter(is_array($data['quorum_names'] ?? null) ? $data['quorum_names'] : [], is_string(...))),
            (bool) ($manager['available'] ?? false),
            CephDetails::figures($data),
        );
    }
}

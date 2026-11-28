<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Proxmox\Data\VmResource;
use App\Proxmox\Resources\ClusterResource;

/**
 * @phpstan-type HaSnapshot array{synced_at: string, quorate: bool, manager: string|null, resources: list<array{sid: string, name: string|null, node: string|null, requested: string, observed: string|null}>}
 */
final class ClusterHa
{
    /**
     * @param  list<VmResource>  $guests
     * @return HaSnapshot
     */
    public static function read(ClusterResource $api, bool $quorate, array $guests): array
    {
        $manager = null;
        $services = [];
        foreach ($api->haStatus() as $entry) {
            $type = $entry['type'] ?? null;
            if ($type === 'master') {
                $manager = self::value($entry, 'status');
            } elseif ($type === 'service') {
                $sid = self::value($entry, 'sid');
                $id = self::value($entry, 'id');
                if ($sid === null && $id !== null && str_starts_with($id, 'service:')) {
                    $sid = substr($id, strlen('service:'));
                }
                if ($sid !== null) {
                    $services[$sid] = $entry;
                }
            }
        }

        $vms = [];
        foreach ($guests as $guest) {
            if ($guest->type === 'qemu' && ! $guest->template) {
                $vms["vm:{$guest->vmid}"] = $guest;
            }
        }

        $resources = [];
        foreach ($api->haResources() as $entry) {
            $sid = self::value($entry, 'sid');
            if ($sid === null || preg_match('/^vm:[0-9]+$/D', $sid) !== 1) {
                continue;
            }

            $vm = $vms[$sid] ?? null;
            $service = $services[$sid] ?? [];
            $resources[] = [
                'sid' => $sid,
                'name' => $vm?->name,
                'node' => $vm->node ?? self::value($service, 'node'),
                'requested' => self::value($entry, 'state') ?? 'started',
                'observed' => self::value($service, 'state') ?? self::value($service, 'crm_state') ?? self::value($service, 'status'),
            ];
        }

        usort($resources, fn (array $a, array $b) => strnatcmp($a['sid'], $b['sid']));

        return ['synced_at' => now()->format(DATE_ATOM), 'quorate' => $quorate, 'manager' => $manager, 'resources' => $resources];
    }

    /** @param array<string, mixed> $entry */
    private static function value(array $entry, string $key): ?string
    {
        $value = $entry[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}

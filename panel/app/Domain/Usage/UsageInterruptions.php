<?php

declare(strict_types=1);

namespace App\Domain\Usage;

use App\Enums\GuestType;
use App\Jobs\RecoverUsage;
use App\Models\Cluster;
use App\Models\Server;
use App\Proxmox\Exceptions\ProxmoxAuthenticationFailed;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxTlsVerificationFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** One missed collection per panel server, independent of the lifetime of its VMID. */
final class UsageInterruptions
{
    /** @param iterable<Server> $servers */
    public static function record(iterable $servers, CarbonImmutable $slot, ProxmoxException $error): void
    {
        $reason = match (true) {
            $error instanceof ProxmoxTlsVerificationFailed => 'tls',
            $error instanceof ProxmoxAuthenticationFailed => 'auth',
            $error instanceof ProxmoxUnreachable => 'unreachable',
            default => 'api',
        };

        $rows = [];
        foreach ($servers as $server) {
            if ($server->guest_type === GuestType::Qemu) {
                $rows[] = ['server_id' => $server->id, 'cluster_id' => $server->cluster_id,
                    'node_id' => $server->node_id, 'vmid' => $server->vmid, 'memory_mib' => $server->memory_mib,
                    'slot' => $slot, 'reason' => $reason];
            }
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('usage_interruptions')->insertOrIgnore($chunk);
        }
    }

    /** @param array<int, int|string> $sampled */
    public static function resume(Cluster $cluster, array $sampled): void
    {
        $ids = DB::table('usage_interruptions')->where('cluster_id', $cluster->id)
            ->where('recovered', false)->where('slot', '>', now()->subDay())
            ->distinct()->pluck('server_id')->all();
        foreach (array_intersect($ids, $sampled) as $id) {
            RecoverUsage::dispatch((int) $id);
        }
    }

    public static function prune(): void
    {
        DB::table('usage_interruptions')->where('slot', '<', now()->subDays(366))->limit(1000)->delete();
    }

    /** @return list<array{from: string, to: string, reason: string, recovered: bool}> */
    public static function intervals(Server $server, string $from, string $to): array
    {
        $rows = DB::table('usage_interruptions')->where('server_id', $server->id)
            ->whereBetween('slot', [CarbonImmutable::parse($from), CarbonImmutable::parse($to)])
            ->orderBy('slot')->get(['slot', 'reason', 'recovered']);
        $result = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse($row->slot);
            $end = $start->addMinutes(UsageCollector::INTERVAL_MINUTES)->toIso8601String();
            $last = array_key_last($result);
            if ($last !== null && $result[$last]['to'] === $start->toIso8601String()
                && $result[$last]['reason'] === $row->reason && $result[$last]['recovered'] === (bool) $row->recovered) {
                $result[$last]['to'] = $end;
            } else {
                $result[] = ['from' => $start->toIso8601String(), 'to' => $end, 'reason' => (string) $row->reason, 'recovered' => (bool) $row->recovered];
            }
        }

        return $result;
    }
}

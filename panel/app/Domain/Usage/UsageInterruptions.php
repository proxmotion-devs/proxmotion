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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** One missed collection per panel server, independent of the lifetime of its VMID. */
final class UsageInterruptions
{
    public const int DAYS = 30;

    public const int SPACING = 5;

    /**
     * Seconds the start gate stays closed after a repair. An idle worker looks for delayed
     * jobs every three seconds, so two of them SPACING apart may start only this far apart.
     */
    public const int GATE = 2;

    /**
     * A stopped scheduler cannot log failures. Keep its last attempt in SQL, including
     * failed attempts, so a restart creates one bounded range per guest, not 8640 rows.
     *
     * @param  Collection<int, Server>  $servers
     */
    public static function checkpoint(Cluster $cluster, Collection $servers, CarbonImmutable $slot): void
    {
        $previous = $cluster->usage_checked_at?->toImmutable();
        if ($previous === null) {
            // First run after upgrading: use the newest durable counter as a lower bound.
            $time = $servers->max(fn (Server $s) => $s->usage_counters['time'] ?? 0);
            $previous = $time ? CarbonImmutable::createFromTimestamp((int) $time)->floorMinutes(5) : $slot;
        }

        if ($previous->addMinutes(5) < $slot) {
            $start = $previous->addMinutes(5)->max($slot->subDays(self::DAYS));
            $rows = [];
            foreach ($servers as $server) {
                if ($server->guest_type !== GuestType::Qemu || ! $server->created_at) {
                    continue;
                }
                $from = $start->max($server->created_at->toImmutable()->ceilMinutes(5));
                if ($from < $slot) {
                    $rows[] = ['server_id' => $server->id, 'cluster_id' => $cluster->id, 'node_id' => $server->node_id,
                        'vmid' => $server->vmid, 'memory_mib' => $server->memory_mib, 'slot' => $from, 'ends_at' => $slot, 'reason' => 'paused'];
                }
            }
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('usage_interruptions')->insertOrIgnore($chunk);
            }
        }
        DB::table('clusters')->where('id', $cluster->id)->update(['usage_checked_at' => $slot]);
        $cluster->usage_checked_at = Carbon::instance($slot);
    }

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
        if ($sampled === []) {
            return;
        }
        // Reserve at most 50 staggered jobs per five-minute collection per cluster.
        $ids = DB::table('usage_interruptions')->where('cluster_id', $cluster->id)
            ->where('recovered', false)
            ->where(fn ($q) => $q->where('slot', '>=', now()->subDays(self::DAYS))
                ->orWhere('ends_at', '>', now()->subDays(self::DAYS)))
            ->where(fn ($q) => $q->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
            ->whereIntegerInRaw('server_id', $sampled)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('servers')
                ->whereColumn('servers.id', 'usage_interruptions.server_id')
                ->whereColumn('servers.cluster_id', 'usage_interruptions.cluster_id')
                ->whereColumn('servers.node_id', 'usage_interruptions.node_id')
                ->whereColumn('servers.vmid', 'usage_interruptions.vmid'))
            ->groupBy('server_id')->orderByRaw('MIN(retry_at IS NOT NULL), MIN(retry_at), MIN(slot), server_id')
            ->limit(50)->pluck('server_id');

        foreach ($ids as $index => $id) {
            RecoverUsage::dispatch((int) $id)->delay($index * self::SPACING);
        }
    }

    /**
     * Slots are stored as the panel's wall time (now() in app.timezone), so they are
     * read and written back in that zone, never in UTC.
     */
    private static function zone(): string
    {
        return (string) config('app.timezone');
    }

    private static function wall(int $timestamp): string
    {
        return CarbonImmutable::createFromTimestamp($timestamp, self::zone())->format('Y-m-d H:i:s');
    }

    /**
     * Split only where the result changes. Keep a month of downtime compact.
     *
     * @param  array<int, mixed>  $ids
     * @param  array<int, bool>  $done  timestamp => half-hour precision
     */
    public static function complete(array $ids, array $done): void
    {
        $rows = DB::table('usage_interruptions')->whereIntegerInRaw('id', $ids)->where('recovered', false)
            ->orderBy('slot')->lockForUpdate()->get();
        $parts = [];
        $remove = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse($row->slot, self::zone())->getTimestamp();
            $until = $row->ends_at ? CarbonImmutable::parse($row->ends_at, self::zone())->getTimestamp() : $start + 300;
            $remove[] = $row->id;
            for ($t = $start; $t < $until; $t += 300) {
                $coarse = $done[$t] ?? null;
                if ($t !== $start && $coarse === ($done[$t - 300] ?? null)) {
                    continue;
                }
                $last = array_key_last($parts);
                if ($last !== null && $t !== $start) {
                    $parts[$last]['ends_at'] = self::wall($t);
                }
                if ($last !== null && $t === $start && $parts[$last]['ends_at'] === self::wall($t)
                    && $parts[$last]['reason'] === $row->reason && $parts[$last]['memory_mib'] === $row->memory_mib
                    && $parts[$last]['coarse'] === ($coarse ?? false) && $parts[$last]['recovered'] === ($coarse !== null)) {
                    $parts[$last]['ends_at'] = self::wall($until);

                    continue;
                }
                $parts[] = ['server_id' => $row->server_id, 'node_id' => $row->node_id, 'cluster_id' => $row->cluster_id,
                    'memory_mib' => $row->memory_mib, 'vmid' => $row->vmid, 'reason' => $row->reason,
                    'slot' => self::wall($t), 'ends_at' => self::wall($until),
                    'recovered' => $coarse !== null, 'coarse' => $coarse ?? false, 'retry_at' => $row->retry_at];
            }
        }
        DB::table('usage_interruptions')->whereIntegerInRaw('id', $remove)->delete();
        foreach (array_chunk($parts, 80) as $chunk) {
            DB::table('usage_interruptions')->insert($chunk);
        }
    }

    public static function prune(): void
    {
        DB::table('usage_interruptions')->where('slot', '<', now()->subDays(366))->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '<', now()->subDays(366)))->limit(1000)->delete();
    }

    /** @return list<array{from: string, to: string, reason: string, recovered: bool, coarse: bool}> */
    public static function intervals(Server $server, string $from, string $to): array
    {
        $tz = date_default_timezone_get();
        $fromAt = CarbonImmutable::parse($from)->setTimezone($tz);
        $toAt = CarbonImmutable::parse($to)->setTimezone($tz);

        $rows = DB::table('usage_interruptions')->where('server_id', $server->id)
            ->where('slot', '<', $toAt)
            ->where(fn ($q) => $q->where('ends_at', '>', $fromAt)
                ->orWhere('slot', '>=', $fromAt->subMinutes(5)))
            ->orderBy('slot')->get(['slot', 'reason', 'recovered', 'ends_at', 'coarse']);
        $result = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse($row->slot);
            $end = ($row->ends_at ? CarbonImmutable::parse($row->ends_at) : $start->addMinutes(5))->toIso8601String();
            $start = $start->max($fromAt);
            $last = array_key_last($result);
            if ($last !== null && $result[$last]['to'] === $start->toIso8601String()
                && $result[$last]['coarse'] === (bool) $row->coarse && $result[$last]['reason'] === $row->reason && $result[$last]['recovered'] === (bool) $row->recovered) {
                $result[$last]['to'] = $end;
            } else {
                $result[] = ['from' => $start->toIso8601String(), 'to' => $end, 'reason' => (string) $row->reason, 'recovered' => (bool) $row->recovered, 'coarse' => (bool) $row->coarse];
            }
        }

        return $result;
    }
}

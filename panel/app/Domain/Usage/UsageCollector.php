<?php

declare(strict_types=1);

namespace App\Domain\Usage;

use App\Enums\ServerStatus;
use App\Models\Cluster;
use App\Models\Server;
use App\Models\TrafficPeriod;
use App\Models\UsageSample;
use App\Proxmox\Data\VmResource;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Collects what the servers of a cluster use (docs/adr/0039): one
 * GET /cluster/resources per cluster, one sample per server, and the
 * traffic since the previous collection added to the server's period.
 *
 * Proxmox's network and disk figures are counters since the VM process
 * started. A counter that went down, or a shorter uptime, means a restart:
 * the new value is counted from zero.
 */
final readonly class UsageCollector
{
    /** How often usage:collect runs; the usage limits count samples by it. */
    public const int INTERVAL_MINUTES = 5;

    public function __construct(private ProxmoxClientFactory $clients) {}

    /**
     * @return Collection<int, Server> the servers sampled
     *
     * @throws ProxmoxException when the cluster does not answer
     */
    public function collect(Cluster $cluster): Collection
    {
        $servers = Server::query()
            ->where('cluster_id', $cluster->id)
            ->whereIn('status', [ServerStatus::Active, ServerStatus::Suspended])
            ->get();

        if ($servers->isEmpty()) {
            return $servers;
        }

        $slot = now()->toImmutable()->floorMinutes(self::INTERVAL_MINUTES);
        UsageInterruptions::checkpoint($cluster, $servers, $slot);
        try {
            $resources = $this->clients->forCluster($cluster)->cluster()->guests();
        } catch (ProxmoxException $e) {
            UsageInterruptions::record($servers, $slot, $e);
            throw $e;
        }

        $guests = collect($resources)
            ->filter(fn (VmResource $guest) => $guest->type === 'qemu' && ! $guest->template)
            ->keyBy('vmid');

        $now = now();
        $period = TrafficPeriods::start($now)->toDateString();
        $samples = [];
        $sampled = new Collection;
        $time = $now->getTimestamp();

        // Filter to servers with a reporting guest and process in deterministic id-ordered
        // chunks so 1,000+ servers do ~20 transactions instead of 1,000 sequential commits.
        $eligible = [];

        foreach ($servers->sortBy('id') as $server) {
            $guest = $guests->get($server->vmid);

            // Listed without a status (or as unknown) while its node, corosync or pvestatd
            // is not reporting: its counters read zero. Keeping them would count the whole
            // lifetime's traffic again once the node is back.
            if (! $guest instanceof VmResource || $guest->status === null || $guest->status === 'unknown') {
                continue;
            }

            $eligible[] = ['server' => $server, 'guest' => $guest];
        }

        foreach (array_chunk($eligible, 50) as $chunk) {
            /** @var list<array{server: Server, sample: array{cpu_percent: float|null, memory_percent: float|null, disk_read_bps: int|null, disk_write_bps: int|null, net_in_bps: int|null, net_out_bps: int|null}, counters: array{time: int, uptime: int|null, net_in: int|null, net_out: int|null, disk_read: int|null, disk_write: int|null}}> $chunkRecorded */
            $chunkRecorded = DB::transaction(function () use ($chunk, $cluster, $time, $period): array {
                $ids = array_map(fn (array $entry): int => $entry['server']->id, $chunk);
                $locked = Server::query()
                    ->whereIn('id', $ids)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $results = [];
                $periodSeeds = [];
                $trafficIncrements = [];
                $counterUpdates = [];
                $timestamp = now();

                foreach ($chunk as $entry) {
                    $server = $entry['server'];
                    $guest = $entry['guest'];
                    $fresh = $locked->get($server->id);

                    if ($fresh === null
                        || ! in_array($fresh->status, [ServerStatus::Active, ServerStatus::Suspended], true)
                        || $fresh->cluster_id !== $cluster->id
                        || $fresh->vmid !== $server->vmid) {
                        continue;
                    }

                    $previous = $fresh->usage_counters;

                    if ($previous !== null && $time < (int) $previous['time']) {
                        continue;
                    }

                    [$sample, $traffic, $counters] = $this->measure($fresh, $guest, $time);

                    if ($previous !== null && $time === (int) $previous['time'] && $counters === $previous) {
                        continue;
                    }

                    if ($traffic['in'] > 0 || $traffic['out'] > 0) {
                        $periodSeeds[] = [
                            'server_id' => $fresh->id,
                            'period_start' => $period,
                            'in_bytes' => 0,
                            'out_bytes' => 0,
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ];
                        $trafficIncrements[$fresh->id] = $traffic;
                    }

                    $counterUpdates[$fresh->id] = json_encode($counters, JSON_THROW_ON_ERROR);
                    // As it is now: its quota may have been raised while Proxmox was asked.
                    $results[] = ['server' => $fresh, 'sample' => $sample, 'counters' => $counters];
                }

                if ($periodSeeds !== []) {
                    TrafficPeriod::query()->insertOrIgnore($periodSeeds);

                    foreach ($trafficIncrements as $serverId => $traffic) {
                        // Added in the database: two collections never overwrite each other's bytes.
                        TrafficPeriod::query()->where('server_id', $serverId)->forPeriodStart($period)->toBase()->incrementEach(
                            ['in_bytes' => $traffic['in'], 'out_bytes' => $traffic['out']],
                            ['updated_at' => $timestamp],
                        );
                    }
                }

                foreach ($counterUpdates as $serverId => $encodedCounters) {
                    // Without touching updated_at: this is not a change of the server.
                    Server::query()->whereKey($serverId)->update(['usage_counters' => $encodedCounters]);
                }

                return $results;
            });

            foreach ($chunkRecorded as $entry) {
                $server = $entry['server'];
                $samples[] = ['server_id' => $server->id, 'sampled_at' => $now, ...$entry['sample']];
                $server->usage_counters = $entry['counters'];
                $sampled->push($server);
            }
        }

        foreach (array_chunk($samples, 200) as $chunk) {
            UsageSample::query()->insert($chunk);
        }

        return $sampled;
    }

    /**
     * The sample's figures, the bytes since the previous collection and the counters to keep.
     *
     * @return array{0: array{status: string, cpu_percent: float|null, memory_percent: float|null, net_in_rate: float|null, net_out_rate: float|null, net_in_bytes: int|null, net_out_bytes: int|null, disk_read_rate: float|null, disk_write_rate: float|null}, 1: array{in: int, out: int}, 2: array{time: int, uptime: int|null, net_in: int|null, net_out: int|null, disk_read: int|null, disk_write: int|null}}
     */
    private function measure(Server $server, VmResource $guest, int $time): array
    {
        $running = $guest->status === 'running';
        $counters = [
            'time' => $time,
            'uptime' => $guest->uptime,
            'net_in' => $guest->netIn,
            'net_out' => $guest->netOut,
            'disk_read' => $guest->diskRead,
            'disk_write' => $guest->diskWrite,
        ];

        $previous = $server->usage_counters;
        $seconds = $previous === null ? 0 : $time - (int) $previous['time'];
        $restarted = $previous !== null && $guest->uptime !== null && $previous['uptime'] !== null && $guest->uptime < $previous['uptime'];

        // Bytes since the previous collection; nothing the first time (what came before is unknown).
        $delta = function (string $key) use ($counters, $previous, $restarted): ?int {
            $now = $counters[$key];

            if ($previous === null || $now === null) {
                return null;
            }

            $before = $previous[$key];

            if ($before === null) {
                return $restarted ? $now : null;
            }

            return $restarted || $now < $before ? $now : $now - $before;
        };

        $rate = fn (?int $bytes): ?float => $bytes === null || $seconds <= 0 ? null : round($bytes / $seconds, 1);
        $netIn = $delta('net_in');
        $netOut = $delta('net_out');

        return [
            [
                'status' => $guest->status ?? 'unknown',
                // A stopped VM uses nothing, whatever the last figures were.
                'cpu_percent' => ! $running ? 0.0 : ($guest->cpu === null ? null : round($guest->cpu * 100, 1)),
                'memory_percent' => ! $running ? 0.0 : ($guest->memoryUsedBytes === null || ! $guest->memoryBytes ? null : round($guest->memoryUsedBytes / $guest->memoryBytes * 100, 1)),
                'net_in_rate' => $rate($netIn),
                'net_out_rate' => $rate($netOut),
                // Summed into hours and days (docs/adr/0050).
                'net_in_bytes' => $netIn,
                'net_out_bytes' => $netOut,
                'disk_read_rate' => $rate($delta('disk_read')),
                'disk_write_rate' => $rate($delta('disk_write')),
            ],
            ['in' => $netIn ?? 0, 'out' => $netOut ?? 0],
            $counters,
        ];
    }
}

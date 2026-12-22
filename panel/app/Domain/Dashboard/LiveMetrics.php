<?php

declare(strict_types=1);

namespace App\Domain\Dashboard;

use App\Domain\Errors\OperationErrors;
use App\Domain\Settings\PanelSettings;
use App\Enums\DriftType;
use App\Enums\NodeStatus;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\ServerDrift;
use App\Proxmox\Data\ClusterTask;
use App\Proxmox\Data\NodeRrdPoint;
use App\Proxmox\Data\VmResource;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Support\Facades\Cache;

/**
 * What the nodes of each cluster are doing, read in the background by
 * `nodes:stats` and kept in the cache, so the dashboard never waits for
 * Proxmox (docs/adr/0059). Per node: CPU, I/O wait, load, memory (physical,
 * sold to running guests, saved by KSM), network, guests running and
 * stopped, and the guests' disk reads and writes; per cluster its recent
 * Proxmox tasks. History comes from Proxmox's round-robin database (1 hour
 * at each collection, 24 hours every 5 minutes, 7 days every 30 minutes);
 * disk I/O, which that database does not keep for nodes, is kept here.
 */
final class LiveMetrics
{
    /** How long a collection stays in the cache: long enough to show that it is old. */
    private const int KEEP_SECONDS = 8 * 86400;

    /** The Proxmox tasks kept per cluster. */
    public const int TASKS = 50;

    /** How many of the guests with the most network traffic are kept per cluster. */
    public const int TRAFFIC_GUESTS = 30;

    /** @var array<string, array{refresh: int, bucket: int, keep: int}> */
    public const array RANGES = [
        'hour' => ['refresh' => 0, 'bucket' => 0, 'keep' => 3600],
        'day' => ['refresh' => 300, 'bucket' => 300, 'keep' => 86400],
        'week' => ['refresh' => 1800, 'bucket' => 1800, 'keep' => 7 * 86400],
    ];

    public function __construct(private ProxmoxClientFactory $clients) {}

    /**
     * Whether the last collection is older than the interval of Panel settings.
     */
    public static function isDue(): bool
    {
        $last = Cache::get('dashboard.collected_at');

        return ! is_numeric($last) || now()->getTimestamp() - (int) $last >= (int) PanelSettings::get('dashboard_refresh_seconds') - 2;
    }

    /**
     * Reads every active cluster; one that cannot be reached keeps its last
     * figures with the error.
     *
     * @return array<int, string> errors per cluster id
     */
    public function collectAll(): array
    {
        $errors = [];

        foreach (Cluster::query()->where('is_active', true)->with('nodes')->get() as $cluster) {
            try {
                $this->collect($cluster);
            } catch (ProxmoxException $e) {
                app(OperationErrors::class)->collectionFailed($cluster, $e);
                $errors[$cluster->id] = $e->getMessage();
                $this->remember($cluster, ['error' => $e->getMessage()] + self::cluster($cluster->id));
            }
        }

        Cache::forever('dashboard.collected_at', now()->getTimestamp());

        return $errors;
    }

    public function collect(Cluster $cluster): void
    {
        $client = $this->clients->forCluster($cluster);
        $now = now()->getTimestamp();
        // The resource pool's guests and the templates only (docs/adr/0071).
        $listed = $client->cluster()->guests();
        $guests = collect($listed)->filter(fn (VmResource $guest) => ! $guest->template);
        $rates = $this->diskRates($cluster, $guests->all(), $now);
        $counted = $this->counted($cluster, $guests->all());
        $nodes = [];

        foreach ($cluster->nodes as $node) {
            $nodes[$node->id] = $this->node($client, $node, $guests->where('node', $node->name)->all(), $rates, $now, array_filter($counted, fn (VmResource $guest) => $guest->node === $node->name));
        }

        $this->remember($cluster, [
            'collected_at' => $now,
            'error' => null,
            'nodes' => $nodes,
            'tasks' => $this->tasks($client, $listed),
            'traffic' => self::heaviestTraffic($guests->all(), $rates),
        ]);
    }

    /**
     * The running guests with the most network traffic per second, heaviest first.
     *
     * @param  array<int, VmResource>  $guests
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $rates
     * @return list<array{vmid: int, name: string|null, node: string, in: float, out: float}>
     */
    private static function heaviestTraffic(array $guests, array $rates): array
    {
        $rows = [];

        foreach ($guests as $guest) {
            if (isset($rates[$guest->vmid])) {
                $rows[] = ['vmid' => $guest->vmid, 'name' => $guest->name, 'node' => $guest->node, 'in' => $rates[$guest->vmid][2], 'out' => $rates[$guest->vmid][3]];
            }
        }

        usort($rows, fn (array $a, array $b) => ($b['in'] + $b['out']) <=> ($a['in'] + $a['out']));

        return array_slice($rows, 0, self::TRAFFIC_GUESTS);
    }

    /**
     * The guests the VM counts show: those the drift report watches, i.e. the
     * VMs of the cluster's resource pool (all of them without one), less the
     * ones an administrator ignored there as not managed by the panel.
     *
     * @param  array<int, VmResource>  $guests
     * @return array<int, VmResource>
     */
    private function counted(Cluster $cluster, array $guests): array
    {
        $ignored = ServerDrift::query()
            ->where('cluster_id', $cluster->id)
            ->where('type', DriftType::UnmanagedVm)
            ->whereNull('resolved_at')
            ->whereNotNull('dismissed_at')
            ->pluck('vmid')
            ->all();

        return array_filter($guests, fn (VmResource $guest) => ($cluster->resource_pool === null || $guest->pool === $cluster->resource_pool)
            && ! in_array($guest->vmid, $ignored, true));
    }

    /**
     * The last collection of a cluster.
     *
     * @return array{collected_at: int|null, error: string|null, nodes: array<int, array<string, mixed>>, tasks: list<array<string, mixed>>, traffic: list<array<string, mixed>>}
     */
    public static function cluster(int $clusterId): array
    {
        $data = Cache::get("dashboard.live.{$clusterId}");
        $data = is_array($data) ? $data : [];
        /** @var array<int, array<string, mixed>> $nodes */
        $nodes = is_array($data['nodes'] ?? null) ? $data['nodes'] : [];
        /** @var list<array<string, mixed>> $tasks */
        $tasks = is_array($data['tasks'] ?? null) ? array_values($data['tasks']) : [];

        return [
            'collected_at' => is_int($data['collected_at'] ?? null) ? $data['collected_at'] : null,
            'error' => is_string($data['error'] ?? null) ? $data['error'] : null,
            'nodes' => $nodes,
            'tasks' => $tasks,
            'traffic' => is_array($data['traffic'] ?? null) ? array_values($data['traffic']) : [],
        ];
    }

    /**
     * A node's history over one of RANGES: time, CPU %, I/O wait %, memory %,
     * bytes in and out per second, disk read and write per second.
     *
     * @return list<list<mixed>>
     */
    public static function history(int $nodeId, string $range): array
    {
        return self::histories([$nodeId], $range)[$nodeId] ?? [];
    }

    /**
     * Batch-read history for many nodes in a single cache round-trip.
     *
     * @param  list<int>  $nodeIds
     * @return array<int, list<list<mixed>>>
     */
    public static function histories(array $nodeIds, string $range): array
    {
        if ($nodeIds === []) {
            return [];
        }

        $keys = [];
        foreach ($nodeIds as $nodeId) {
            $keys[] = "dashboard.rrd.{$nodeId}.{$range}";
            $keys[] = "dashboard.diskio.{$nodeId}.{$range}";
        }

        $cached = Cache::many($keys);
        $bucket = max(60, self::RANGES[$range]['bucket'] ?: 60);
        $result = [];

        foreach ($nodeIds as $nodeId) {
            $rrd = $cached["dashboard.rrd.{$nodeId}.{$range}"] ?? null;
            $disk = $cached["dashboard.diskio.{$nodeId}.{$range}"] ?? null;
            $result[$nodeId] = self::mergeHistory(
                is_array($rrd) ? $rrd : [],
                is_array($disk) ? $disk : [],
                $bucket,
            );
        }

        return $result;
    }

    /**
     * Two-pointer merge of time-sorted RRD and disk I/O series in O(R + D).
     *
     * @param  array<int, mixed>  $rrd
     * @param  array<int, mixed>  $disk
     * @return list<list<mixed>>
     */
    private static function mergeHistory(array $rrd, array $disk, int $bucket): array
    {
        $diskRows = array_values(array_filter($disk, fn (mixed $row): bool => is_array($row) && isset($row[0]) && is_numeric($row[0])));
        $diskCount = count($diskRows);
        $cursor = 0;
        $points = [];

        foreach ($rrd as $point) {
            if (! is_array($point)) {
                continue;
            }

            $time = (int) ($point[0] ?? 0);

            while ($cursor + 1 < $diskCount && (int) $diskRows[$cursor + 1][0] <= $time) {
                $cursor++;
            }

            $io = null;
            foreach ([$cursor, $cursor + 1] as $idx) {
                if (! isset($diskRows[$idx])) {
                    continue;
                }

                $candidate = $diskRows[$idx];
                $diff = abs((int) $candidate[0] - $time);

                if ($diff <= $bucket && ($io === null || $diff < abs((int) $io[0] - $time))) {
                    $io = $candidate;
                }
            }

            $points[] = [...array_values($point), $io[1] ?? null, $io[2] ?? null];
        }

        return $points;
    }

    /**
     * @param  array<int, VmResource>  $guests  the node's guests
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $rates  disk reads and writes, network in and out per second per VMID
     * @param  array<int, VmResource>  $counted  the node's guests the VM counts show (counted())
     * @return array<string, mixed>
     */
    private function node(ProxmoxClient $client, Node $node, array $guests, array $rates, int $now, array $counted): array
    {
        // Sold vCPUs and memory, and disk rates, are the node's whole load.
        $running = array_filter($guests, fn (VmResource $guest) => $guest->status === 'running');
        $countedRunning = array_filter($counted, fn (VmResource $guest) => $guest->status === 'running');
        $read = array_sum(array_map(fn (VmResource $guest) => $rates[$guest->vmid][0] ?? 0.0, $running));
        $write = array_sum(array_map(fn (VmResource $guest) => $rates[$guest->vmid][1] ?? 0.0, $running));
        $previous = self::cluster($node->cluster_id)['nodes'][$node->id] ?? [];
        $figures = [
            'online' => $node->status === NodeStatus::Online,
            'error' => null,
            'vms_running' => count($countedRunning),
            'vms_stopped' => count($counted) - count($countedRunning),
            'vcpus_sold' => array_sum(array_map(fn (VmResource $guest) => $guest->cpus ?? 0, $running)),
            'memory_sold' => array_sum(array_map(fn (VmResource $guest) => $guest->memoryBytes ?? 0, $running)),
            'disk_read' => $read,
            'disk_write' => $write,
            // What its guests received and sent, without the node's own traffic and the network's noise.
            'guest_net_in' => array_sum(array_map(fn (VmResource $guest) => $rates[$guest->vmid][2] ?? 0.0, $running)),
            'guest_net_out' => array_sum(array_map(fn (VmResource $guest) => $rates[$guest->vmid][3] ?? 0.0, $running)),
        ];

        if ($node->status !== NodeStatus::Online) {
            return $figures + ['cpu' => null, 'iowait' => null, 'load' => [], 'cpus' => $node->cpu_cores, 'memory_used' => null,
                'memory_total' => $node->memory_bytes, 'ksm_bytes' => null, 'net_in' => null, 'net_out' => null, 'iowait_high_since' => null];
        }

        try {
            $status = $client->nodes()->status($node->name);
            $hour = $client->nodes()->rrd($node->name, 'hour');
        } catch (ProxmoxException $e) {
            return ['error' => $e->getMessage()] + $figures + ['cpu' => null, 'iowait' => null, 'load' => [], 'cpus' => $node->cpu_cores,
                'memory_used' => null, 'memory_total' => $node->memory_bytes, 'ksm_bytes' => null, 'net_in' => null, 'net_out' => null, 'iowait_high_since' => null];
        }

        $this->storeRrd($node, 'hour', $hour);

        foreach (['day', 'week'] as $range) {
            if (now()->getTimestamp() - (int) Cache::get("dashboard.rrd.{$node->id}.{$range}.at", 0) >= self::RANGES[$range]['refresh']) {
                try {
                    $this->storeRrd($node, $range, $client->nodes()->rrd($node->name, $range));
                } catch (ProxmoxException) {
                    // Kept as it was: shown again at the next try.
                }
            }
        }

        $this->storeDiskIo($node, $now, $read, $write);
        $latest = self::latest($hour);
        $iowait = $status->ioWait === null ? null : round($status->ioWait * 100, 1);
        $highSince = $previous['iowait_high_since'] ?? null;

        return [
            ...$figures,
            'cpu' => $status->cpu === null ? null : round($status->cpu * 100, 1),
            'iowait' => $iowait,
            'load' => $status->loadAverage,
            'cpus' => $status->cpus ?? $node->cpu_cores,
            'cpu_mhz' => $status->cpuMhz,
            'cpu_model' => $status->cpuModel,
            'memory_used' => $status->memoryUsedBytes,
            'memory_total' => $status->memoryTotalBytes ?? $node->memory_bytes,
            'ksm_bytes' => $status->ksmSharedBytes,
            'net_in' => $latest?->netIn,
            'net_out' => $latest?->netOut,
            // Since when I/O wait has stayed above the alert threshold (docs/adr/0059 §4).
            'iowait_high_since' => $iowait !== null && $iowait >= (int) PanelSettings::get('alert_iowait_percent')
                ? (is_int($highSince) ? $highSince : $now) : null,
        ];
    }

    /**
     * @param  list<NodeRrdPoint>  $points
     */
    private function storeRrd(Node $node, string $range, array $points): void
    {
        $rows = [];

        foreach ($points as $point) {
            if ($point->cpu === null && $point->memoryUsedBytes === null && $point->netIn === null) {
                continue;
            }

            $rows[] = [
                $point->time,
                $point->cpu === null ? null : round($point->cpu * 100, 2),
                $point->ioWait === null ? null : round($point->ioWait * 100, 2),
                $point->memoryUsedBytes !== null && $point->memoryTotalBytes ? round($point->memoryUsedBytes / $point->memoryTotalBytes * 100, 2) : null,
                $point->netIn,
                $point->netOut,
            ];
        }

        Cache::put("dashboard.rrd.{$node->id}.{$range}", $rows, self::KEEP_SECONDS);
        Cache::put("dashboard.rrd.{$node->id}.{$range}.at", now()->getTimestamp(), self::KEEP_SECONDS);
    }

    /**
     * Adds a disk I/O sample to each range: every sample for the hour,
     * averages of 5 and 30 minutes for the day and the week.
     */
    private function storeDiskIo(Node $node, int $now, float $read, float $write): void
    {
        foreach (self::RANGES as $range => $spec) {
            $key = "dashboard.diskio.{$node->id}.{$range}";
            $rows = Cache::get($key);
            $rows = is_array($rows) ? $rows : [];
            $time = $spec['bucket'] > 0 ? intdiv($now, $spec['bucket']) * $spec['bucket'] : $now;
            $last = $rows === [] ? null : $rows[array_key_last($rows)];

            if ($spec['bucket'] > 0 && is_array($last) && $last[0] === $time) {
                $count = $last[3] + 1;
                $rows[array_key_last($rows)] = [$time, ($last[1] * $last[3] + $read) / $count, ($last[2] * $last[3] + $write) / $count, $count];
            } else {
                $rows[] = [$time, $read, $write, 1];
            }

            $rows = array_values(array_filter($rows, fn (array $row) => $row[0] > $now - $spec['keep']));
            Cache::put($key, $rows, self::KEEP_SECONDS);
        }
    }

    /**
     * Disk reads and writes and network bytes in and out per second of each
     * running guest, from the change of Proxmox's counters since the previous
     * collection. Counters start again when a guest restarts: such a guest
     * counts from the next collection.
     *
     * Proxmox renews the counters of /cluster/resources only every ten seconds
     * or so (pvestatd), together with the guest's uptime. The change is divided
     * by the change of that uptime, the time between the two readings Proxmox
     * made, not by the time between the panel's collections: a collection eight
     * seconds after the previous one that saw one ten-second step showed a
     * quarter more than the guest sent. A guest whose counters Proxmox has not
     * renewed since keeps its previous reading and rates.
     *
     * @param  array<int, VmResource>  $guests
     * @return array<int, array{0: float, 1: float, 2: float, 3: float}>
     */
    private function diskRates(Cluster $cluster, array $guests, int $now): array
    {
        $key = "dashboard.counters.{$cluster->id}";
        $previous = Cache::get($key);
        $previous = is_array($previous) ? $previous : ['at' => null, 'guests' => []];
        $elapsed = is_int($previous['at']) ? $now - $previous['at'] : 0;
        $rates = [];
        $counters = [];

        foreach ($guests as $guest) {
            if ($guest->status !== 'running' || $guest->diskRead === null || $guest->diskWrite === null) {
                continue;
            }

            $uptime = $guest->uptime ?? 0;
            $before = $previous['guests'][$guest->vmid] ?? null;
            $counters[$guest->vmid] = [$guest->diskRead, $guest->diskWrite, $uptime, $guest->netIn ?? 0, $guest->netOut ?? 0];

            if ($elapsed <= 0 || ! is_array($before) || $guest->diskRead < $before[0] || $guest->diskWrite < $before[1] || $uptime < $before[2]) {
                continue;
            }

            // Not renewed by Proxmox since the previous collection: keep that reading and its rates.
            if ($uptime === $before[2] && $guest->diskRead === $before[0] && $guest->diskWrite === $before[1] && ($guest->netIn ?? 0) === ($before[3] ?? null) && ($guest->netOut ?? 0) === ($before[4] ?? null)) {
                $counters[$guest->vmid] = $before;

                $kept = $before[5] ?? null;

                if (is_array($kept) && count($kept) === 4) {
                    $rates[$guest->vmid] = [(float) $kept[0], (float) $kept[1], (float) $kept[2], (float) $kept[3]];
                }

                continue;
            }

            // Collections stored before the uptime was the divisor: the time between collections.
            $seconds = (float) ($uptime > $before[2] ? $uptime - $before[2] : $elapsed);
            // Network counters of an older collection may be missing: counted from the next one.
            $in = is_int($before[3] ?? null) && ($guest->netIn ?? 0) >= $before[3] ? (($guest->netIn ?? 0) - $before[3]) / $seconds : 0.0;
            $out = is_int($before[4] ?? null) && ($guest->netOut ?? 0) >= $before[4] ? (($guest->netOut ?? 0) - $before[4]) / $seconds : 0.0;
            $rates[$guest->vmid] = [($guest->diskRead - $before[0]) / $seconds, ($guest->diskWrite - $before[1]) / $seconds, $in, $out];
            $counters[$guest->vmid][5] = $rates[$guest->vmid];
        }

        Cache::put($key, ['at' => $now, 'guests' => $counters], self::KEEP_SECONDS);

        return $rates;
    }

    /**
     * @param  list<VmResource>  $guests  the guests the cluster lists (tasks of others are left out)
     * @return list<array<string, mixed>>
     */
    private function tasks(ProxmoxClient $client, array $guests): array
    {
        try {
            $tasks = $client->cluster()->tasks($guests);
        } catch (ProxmoxException) {
            return [];
        }

        usort($tasks, fn (ClusterTask $a, ClusterTask $b) => $b->startTime <=> $a->startTime);
        $failedSince = now()->getTimestamp() - 86400;

        return [
            ...array_map(fn (ClusterTask $task) => [
                'upid' => $task->upid,
                'node' => $task->node,
                'type' => $task->type,
                'id' => $task->id,
                'user' => $task->user,
                'started_at' => $task->startTime,
                'ended_at' => $task->endTime,
                'status' => $task->status,
                'running' => $task->isRunning(),
                'failed' => $task->failed(),
            ], array_slice($tasks, 0, self::TASKS)),
            // Failures older than the newest few still count for the alerts.
            ...array_map(fn (ClusterTask $task) => [
                'upid' => $task->upid,
                'node' => $task->node,
                'type' => $task->type,
                'id' => $task->id,
                'user' => $task->user,
                'started_at' => $task->startTime,
                'ended_at' => $task->endTime,
                'status' => $task->status,
                'running' => false,
                'failed' => true,
                'older' => true,
            ], array_values(array_filter(
                array_slice($tasks, self::TASKS),
                fn (ClusterTask $task) => $task->failed() && $task->startTime >= $failedSince,
            ))),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function remember(Cluster $cluster, array $data): void
    {
        Cache::put("dashboard.live.{$cluster->id}", $data, self::KEEP_SECONDS);
    }

    /**
     * @param  list<NodeRrdPoint>  $points
     */
    private static function latest(array $points): ?NodeRrdPoint
    {
        for ($i = count($points) - 1; $i >= 0; $i--) {
            if ($points[$i]->netIn !== null) {
                return $points[$i];
            }
        }

        return null;
    }
}

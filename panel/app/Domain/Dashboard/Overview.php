<?php

declare(strict_types=1);

namespace App\Domain\Dashboard;

use App\Domain\Access\AccessScope;
use App\Domain\Settings\PanelSettings;
use App\Enums\IpVersion;
use App\Enums\NodeStatus;
use App\Enums\ServerStatus;
use App\Enums\StorageHealth;
use App\Models\IpAddress;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\OsTemplate;
use App\Models\Package;
use App\Models\Server;
use App\Models\Storage;
use App\Models\Task;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What the live dashboard shows for a set of nodes: all of them, a cluster's
 * or one node (docs/adr/0059 §4, §5). Live figures come from LiveMetrics'
 * cache only, so nothing here waits for Proxmox.
 */
final readonly class Overview
{
    /** How long I/O wait must stay high before it is an alert (docs/adr/0059 §3). */
    public const int IOWAIT_SUSTAINED_SECONDS = 300;

    public const array RANGES = ['hour', 'day', 'week'];

    /** How many rows the recent tasks, packages and OS templates show. */
    public const int TASKS = 15;

    /** The most tasks "Show more" lists. */
    public const int MAX_TASKS = 150;

    /**
     * The recent tasks' filters and length from the page's query.
     *
     * @return array{limit: int, source: string|null, status: string|null}
     */
    public static function taskQuery(Request $request): array
    {
        $source = $request->query('tasks_source');
        $status = $request->query('tasks_status');

        return [
            'limit' => max(self::TASKS, min(self::MAX_TASKS, (int) $request->query('tasks_limit', (string) self::TASKS))),
            'source' => in_array($source, ['panel', 'proxmox'], true) ? $source : null,
            'status' => in_array($status, ['running', 'succeeded', 'failed'], true) ? $status : null,
        ];
    }

    public const int TOP = 5;

    /**
     * @param  Collection<int, Node>  $nodes
     * @param  bool  $everything  whether the nodes are all of them, so servers not on a node count too
     */
    public function __construct(private Collection $nodes, private bool $everything = false) {}

    /**
     * The nodes not removed from the panel, with their clusters, optionally only
     * those of one cluster or one node.
     */
    public static function for(?int $clusterId = null, ?int $nodeId = null): self
    {
        return new self(Node::query()->inScope()
            ->with('cluster:id,uuid,name,is_active,token_id,incoming_token_id')
            ->when($clusterId !== null, fn (Builder $query) => $query->where('cluster_id', $clusterId))
            ->when($nodeId !== null, fn (Builder $query) => $query->whereKey($nodeId))
            ->orderBy('cluster_id')->orderBy('name')
            ->get(), $clusterId === null && $nodeId === null && AccessScope::current()->unrestricted);
    }

    /**
     * Per node what LiveMetrics read last, with the cluster's collection time
     * and error.
     *
     * @return array{collected_at: string|null, errors: list<array{cluster: string, error: string}>, nodes: list<array<string, mixed>>, totals: array<string, int|float|null>}
     */
    public function live(): array
    {
        $now = now()->getTimestamp();
        $rows = [];
        $errors = [];
        $collected = [];

        foreach ($this->nodes->groupBy('cluster_id') as $nodes) {
            /** @var Node $first */
            $first = $nodes->first();
            $cluster = LiveMetrics::cluster($first->cluster_id);

            if ($cluster['collected_at'] !== null) {
                $collected[] = (int) $cluster['collected_at'];
            }

            if ($cluster['error'] !== null) {
                $errors[] = ['cluster' => $first->cluster->name, 'error' => Str::limit((string) $cluster['error'], 300)];
            }

            foreach ($nodes as $node) {
                /** @var array<string, mixed> $figures */
                $figures = $cluster['nodes'][$node->id] ?? [];
                $highSince = is_numeric($figures['iowait_high_since'] ?? null) ? (int) $figures['iowait_high_since'] : null;

                $rows[] = [
                    'uuid' => $node->uuid,
                    'name' => $node->name,
                    'cluster' => ['uuid' => $node->cluster->uuid, 'name' => $node->cluster->name],
                    'status' => $node->status->value,
                    'is_maintenance' => $node->is_maintenance,
                    'read' => $figures !== [],
                    'error' => $figures['error'] ?? null,
                    'cpu' => $figures['cpu'] ?? null,
                    'iowait' => $figures['iowait'] ?? null,
                    'iowait_alert' => $highSince !== null && $now - $highSince >= self::IOWAIT_SUSTAINED_SECONDS,
                    'load' => $figures['load'][0] ?? null,
                    'cpus' => $figures['cpus'] ?? $node->cpu_cores,
                    'cpu_mhz' => $figures['cpu_mhz'] ?? null,
                    'cpu_model' => $figures['cpu_model'] ?? null,
                    // The clock of all its threads and the part of it in use, in MHz.
                    'cpu_total_mhz' => is_numeric($figures['cpu_mhz'] ?? null) && is_numeric($figures['cpus'] ?? null) ? round((float) $figures['cpu_mhz'] * (int) $figures['cpus']) : null,
                    'cpu_used_mhz' => is_numeric($figures['cpu_mhz'] ?? null) && is_numeric($figures['cpus'] ?? null) && is_numeric($figures['cpu'] ?? null)
                        ? round((float) $figures['cpu_mhz'] * (int) $figures['cpus'] * (float) $figures['cpu'] / 100) : null,
                    'memory_used' => $figures['memory_used'] ?? null,
                    'memory_total' => $figures['memory_total'] ?? $node->memory_bytes,
                    'memory_sold' => $figures['memory_sold'] ?? null,
                    'memory_overcommit' => (float) $node->memory_overcommit,
                    'vcpus_sold' => $figures['vcpus_sold'] ?? null,
                    'ksm_bytes' => $figures['ksm_bytes'] ?? null,
                    'net_in' => $figures['net_in'] ?? null,
                    'net_out' => $figures['net_out'] ?? null,
                    'guest_net_in' => $figures['guest_net_in'] ?? null,
                    'guest_net_out' => $figures['guest_net_out'] ?? null,
                    'disk_read' => $figures['disk_read'] ?? null,
                    'disk_write' => $figures['disk_write'] ?? null,
                    'vms_running' => $figures['vms_running'] ?? null,
                    'vms_stopped' => $figures['vms_stopped'] ?? null,
                ];
            }
        }

        $sum = fn (string $key): int|float|null => ($values = array_filter(array_column($rows, $key), is_numeric(...))) === [] ? null : array_sum($values);

        return [
            // The oldest collection shown, so a stale cluster is never hidden by a fresh one.
            'collected_at' => $collected === [] ? null : Carbon::createFromTimestamp(min($collected))->toIso8601String(),
            'errors' => $errors,
            'nodes' => $rows,
            'totals' => [
                'nodes' => count($rows),
                'nodes_online' => count(array_filter($rows, fn (array $row) => $row['status'] === NodeStatus::Online->value)),
                'vms_running' => $sum('vms_running'),
                'vms_stopped' => $sum('vms_stopped'),
                'memory_used' => $sum('memory_used'),
                'memory_total' => $sum('memory_total'),
                'memory_sold' => $sum('memory_sold'),
                'ksm_bytes' => $sum('ksm_bytes'),
                'cpus' => $sum('cpus'),
                'vcpus_sold' => $sum('vcpus_sold'),
                'cpu_total_mhz' => $sum('cpu_total_mhz'),
                'cpu_used_mhz' => $sum('cpu_used_mhz'),
                'net_in' => $sum('net_in'),
                'net_out' => $sum('net_out'),
                'guest_net_in' => $sum('guest_net_in'),
                'guest_net_out' => $sum('guest_net_out'),
            ],
        ];
    }

    /**
     * The nodes' history over a range, added up per point in time: CPU and
     * I/O wait weighted by the nodes' CPUs, memory by their memory.
     *
     * @return list<array{time: int, cpu: float|null, iowait: float|null, memory: float|null, net_in: float|null, net_out: float|null, disk_read: float|null, disk_write: float|null}>
     */
    public function history(string $range): array
    {
        $range = in_array($range, self::RANGES, true) ? $range : 'hour';
        /** @var array<int, array<string, array{0: float, 1: float}|float>> $buckets */
        $buckets = [];

        $histories = LiveMetrics::histories(
            array_values(array_map(fn (Node $node): int => $node->id, $this->nodes->all())),
            $range,
        );

        foreach ($this->nodes as $node) {
            $cpus = max(1, (int) ($node->cpu_cores ?? 1));
            $memory = max(1, (int) ($node->memory_bytes ?? 1));

            foreach ($histories[$node->id] ?? [] as $point) {
                // Proxmox aligns the points of every node to the same steps.
                $time = (int) $point[0];
                $buckets[$time] ??= [];
                $bucket = &$buckets[$time];
                self::weigh($bucket, 'cpu', $point[1] ?? null, $cpus);
                self::weigh($bucket, 'iowait', $point[2] ?? null, $cpus);
                self::weigh($bucket, 'memory', $point[3] ?? null, $memory);

                foreach (['net_in' => 4, 'net_out' => 5, 'disk_read' => 6, 'disk_write' => 7] as $key => $index) {
                    if (is_numeric($point[$index] ?? null)) {
                        $bucket[$key] = (float) ($bucket[$key] ?? 0) + (float) $point[$index];
                    }
                }
                unset($bucket);
            }
        }

        ksort($buckets);
        $average = fn (mixed $pair): ?float => is_array($pair) && $pair[1] > 0 ? round($pair[0] / $pair[1], 2) : null;
        $total = fn (mixed $value): ?float => is_numeric($value) ? round((float) $value, 2) : null;

        return array_map(fn (array $bucket, int $time) => [
            'time' => $time * 1000,
            'cpu' => $average($bucket['cpu'] ?? null),
            'iowait' => $average($bucket['iowait'] ?? null),
            'memory' => $average($bucket['memory'] ?? null),
            'net_in' => $total($bucket['net_in'] ?? null),
            'net_out' => $total($bucket['net_out'] ?? null),
            'disk_read' => $total($bucket['disk_read'] ?? null),
            'disk_write' => $total($bucket['disk_write'] ?? null),
        ], $buckets, array_keys($buckets));
    }

    /**
     * The newest panel and Proxmox tasks of the nodes, newest first. Proxmox
     * tasks the panel's tokens started are left out: the panel's own task
     * stands for them.
     *
     * @return list<array{source: string, id: string, type: string, target: string|null, server: array{uuid: string, hostname: string, terminated?: bool}|null, node: string|null, user: string|null, status: string, error: string|null, started_at: string|null, finished_at: string|null}>
     */
    public function tasks(int $limit = self::TASKS, ?string $source = null, ?string $status = null): array
    {
        $nodeIds = $this->nodes->modelKeys();
        // A filter by status: running includes the queued ones.
        $statuses = match ($status) {
            'running' => ['queued', 'running'],
            'succeeded', 'failed' => [$status],
            default => null,
        };

        $panel = $source === 'proxmox' ? collect() : Task::query()->inScope()
            // The node a task ran on, or the server's for tasks queued before that was recorded.
            ->where(fn (Builder $query) => $query->whereIn('node_id', $nodeIds)
                ->orWhere(fn (Builder $query) => $query->whereNull('node_id')
                    ->whereHas('server', fn (Builder $query) => $query->whereIn('node_id', $nodeIds))))
            ->when($statuses !== null, fn (Builder $query) => $query->whereIn('status', $statuses))
            ->with('node:id,name', 'server:id,uuid,hostname,node_id,status', 'server.node:id,name')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (Task $task) => [
                'source' => 'panel',
                'id' => $task->uuid,
                'type' => $task->type->value,
                'target' => null,
                'server' => ['uuid' => $task->server->uuid, 'hostname' => $task->server->hostname, 'terminated' => $task->server->status === ServerStatus::Terminated],
                'node' => ($task->node ?? $task->server->node)->name,
                'user' => null,
                'status' => $task->status->value,
                'error' => $task->error === null ? null : Str::limit($task->error, 200),
                'started_at' => ($task->started_at ?? $task->created_at)?->toIso8601String(),
                'finished_at' => $task->finished_at?->toIso8601String(),
            ]);

        $proxmox = [];

        foreach ($source === 'panel' ? [] : $this->nodes->groupBy('cluster_id') as $clusterId => $nodes) {
            $nodeNames = $nodes->pluck('name')->all();
            /** @var Node $first */
            $first = $nodes->first();
            // Tasks the panel started through its tokens are listed as the panel's own.
            $panelUsers = array_values(array_filter(array_map(
                fn (?string $token) => $token === null ? null : Str::before($token, '!'),
                [$first->cluster->token_id, $first->cluster->incoming_token_id],
            )));

            $tasks = array_filter(LiveMetrics::cluster((int) $clusterId)['tasks'], fn (array $task) => in_array($task['node'], $nodeNames, true)
                && ! in_array(Str::before((string) ($task['user'] ?? ''), '!'), $panelUsers, true));
            // The panel's servers the VM tasks are about, so they link to the server.
            $vmids = array_values(array_unique(array_filter(array_map(fn (array $task) => is_numeric($task['id'] ?? null) ? (int) $task['id'] : null, $tasks))));
            $servers = $vmids === [] ? collect() : Server::query()->where('cluster_id', (int) $clusterId)->whereIn('vmid', $vmids)
                ->where('status', '!=', ServerStatus::Terminated)->get(['uuid', 'hostname', 'vmid'])->keyBy('vmid');

            foreach ($tasks as $task) {
                $server = is_numeric($task['id'] ?? null) ? $servers->get((int) $task['id']) : null;

                $proxmox[] = [
                    'source' => 'proxmox',
                    'id' => (string) $task['upid'],
                    'type' => (string) $task['type'],
                    'target' => $task['id'] ?? null,
                    'server' => $server === null ? null : ['uuid' => $server->uuid, 'hostname' => $server->hostname],
                    'node' => (string) $task['node'],
                    'user' => $task['user'] ?? null,
                    'status' => $task['running'] ? 'running' : ($task['failed'] ? 'failed' : 'succeeded'),
                    'error' => $task['failed'] ? Str::limit((string) $task['status'], 200) : null,
                    'started_at' => is_numeric($task['started_at'] ?? null) ? Carbon::createFromTimestamp((int) $task['started_at'])->toIso8601String() : null,
                    'finished_at' => is_numeric($task['ended_at'] ?? null) ? Carbon::createFromTimestamp((int) $task['ended_at'])->toIso8601String() : null,
                ];
            }
        }
        $all = [...$panel->all(), ...$proxmox];
        usort($all, fn (array $a, array $b) => strcmp((string) $b['started_at'], (string) $a['started_at']));

        if ($statuses !== null) {
            $all = array_values(array_filter($all, fn (array $task) => in_array($task['status'], $statuses, true)));
        }

        return array_slice($all, 0, $limit);
    }

    /**
     * The guests with the most network traffic on the nodes shown, heaviest
     * first, as LiveMetrics last measured them; those of the panel link to
     * their server.
     *
     * @return list<array{vmid: int, name: string|null, node: string, cluster: string, in: float, out: float, server: array{uuid: string, hostname: string}|null}>
     */
    public function traffic(int $limit = 20): array
    {
        $rows = [];

        foreach ($this->nodes->groupBy('cluster_id') as $clusterId => $nodes) {
            $nodeNames = $nodes->pluck('name')->all();
            /** @var Node $first */
            $first = $nodes->first();
            $guests = array_filter(LiveMetrics::cluster((int) $clusterId)['traffic'], fn (array $guest) => in_array($guest['node'] ?? null, $nodeNames, true));
            $servers = $guests === [] ? collect() : Server::query()->where('cluster_id', (int) $clusterId)->whereIn('vmid', array_column($guests, 'vmid'))
                ->where('status', '!=', ServerStatus::Terminated)->get(['uuid', 'hostname', 'vmid'])->keyBy('vmid');

            foreach ($guests as $guest) {
                $server = $servers->get((int) $guest['vmid']);
                $rows[] = [
                    'vmid' => (int) $guest['vmid'],
                    'name' => is_string($guest['name'] ?? null) ? $guest['name'] : null,
                    'node' => (string) $guest['node'],
                    'cluster' => $first->cluster->name,
                    'in' => (float) $guest['in'],
                    'out' => (float) $guest['out'],
                    'server' => $server === null ? null : ['uuid' => $server->uuid, 'hostname' => $server->hostname],
                ];
            }
        }

        usort($rows, fn (array $a, array $b) => ($b['in'] + $b['out']) <=> ($a['in'] + $a['out']));

        return array_slice($rows, 0, $limit);
    }

    /**
     * The panel's servers on the nodes that still occupy capacity, by what they are doing.
     *
     * Servers being terminated are counted apart and left out of the total:
     * they are going away, so they are neither live servers nor work in progress.
     *
     * @return array{total: int, active: int, suspended: int, busy: int, terminating: int, error: int}
     */
    public function servers(): array
    {
        /** @var array<string, int> $counts */
        $counts = Server::query()->occupying()
            ->when(! $this->everything, fn (Builder $query) => $query->whereIn('node_id', $this->nodes->modelKeys()))
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $busy = array_filter(ServerStatus::cases(), fn (ServerStatus $status) => $status->isBusy() && $status !== ServerStatus::Terminating);
        $terminating = $counts[ServerStatus::Terminating->value] ?? 0;

        return [
            'total' => array_sum($counts) - $terminating,
            'active' => $counts[ServerStatus::Active->value] ?? 0,
            'suspended' => $counts[ServerStatus::Suspended->value] ?? 0,
            'busy' => array_sum(array_map(fn (ServerStatus $status) => $counts[$status->value] ?? 0, $busy)),
            'terminating' => $terminating,
            'error' => $counts[ServerStatus::Error->value] ?? 0,
        ];
    }

    /**
     * Packages and OS templates with the most servers on the nodes (docs/adr/0059 §4).
     *
     * @return array{packages: list<array{uuid: string, name: string, count: int}>, os_templates: list<array{uuid: string, name: string, count: int}>}
     */
    public function top(): array
    {
        $count = function (string $column): array {
            /** @var array<int, int> $counts */
            $counts = Server::query()->occupying()
                ->whereIn('node_id', $this->nodes->modelKeys())
                ->whereNotNull($column === 'package' ? 'package_id' : 'os_template_id')
                ->toBase()
                ->selectRaw($column === 'package' ? 'package_id as item, count(*) as aggregate' : 'os_template_id as item, count(*) as aggregate')
                ->groupBy('item')
                ->orderByDesc('aggregate')
                ->limit(self::TOP)
                ->pluck('aggregate', 'item')
                ->map(fn ($value): int => (int) $value)
                ->all();

            return $counts;
        };

        $packages = $count('package');
        $templates = $count('os_template');
        $packageNames = Package::query()->whereKey(array_keys($packages))->get(['id', 'uuid', 'name'])->keyBy('id');
        $templateNames = OsTemplate::query()->whereKey(array_keys($templates))->get(['id', 'uuid', 'name'])->keyBy('id');

        $rows = fn (array $counts, $models) => array_values(array_filter(array_map(
            fn (int $id, int $count) => ($model = $models->get($id)) === null ? null : ['uuid' => $model->uuid, 'name' => $model->name, 'count' => $count],
            array_keys($counts),
            $counts,
        )));

        return ['packages' => $rows($packages, $packageNames), 'os_templates' => $rows($templates, $templateNames)];
    }

    /**
     * IPv4 addresses of all pools: how many are taken by servers or moves, or
     * reserved. IPv6 addresses are handed out from the pool's range when
     * needed, so they are not counted (docs/adr/0059 §4).
     *
     * @return array{total: int, used: int, reserved: int, percent: int|null, warning: int, critical: int}
     */
    public static function ipAddresses(): array
    {
        /** @var object{total: int|string, used: int|string|null, reserved: int|string|null}|null $row */
        $row = IpAddress::query()->inScope()
            ->join('ip_pools', 'ip_pools.id', '=', 'ip_addresses.ip_pool_id')
            ->where('ip_pools.version', IpVersion::V4->value)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN ip_addresses.server_id IS NOT NULL OR ip_addresses.server_move_id IS NOT NULL THEN 1 ELSE 0 END) as used')
            ->selectRaw('SUM(CASE WHEN ip_addresses.server_id IS NULL AND ip_addresses.server_move_id IS NULL AND ip_addresses.is_reserved = 1 THEN 1 ELSE 0 END) as reserved')
            ->toBase()
            ->first();

        $total = (int) ($row->total ?? 0);
        $used = (int) ($row->used ?? 0);
        $reserved = (int) ($row->reserved ?? 0);

        return [
            'total' => $total,
            'used' => $used,
            'reserved' => $reserved,
            'percent' => $total === 0 ? null : (int) round(($used + $reserved) / $total * 100),
            'warning' => 80,
            'critical' => (int) PanelSettings::get('alert_ip_pool_percent'),
        ];
    }

    /**
     * Where the live figures turn amber and red (Panel settings → Monitoring).
     *
     * @return array{memory: int, iowait: int, temperature_warning: int, temperature_critical: int}
     */
    public static function thresholds(): array
    {
        return [
            'memory' => (int) PanelSettings::get('alert_memory_percent'),
            'iowait' => (int) PanelSettings::get('alert_iowait_percent'),
            'temperature_warning' => (int) PanelSettings::get('disk_temperature_warning'),
            'temperature_critical' => (int) PanelSettings::get('disk_temperature_critical'),
        ];
    }

    /**
     * When a storage's usage turns amber and red (docs/adr/0047).
     *
     * @return array{warning: int, critical: int}
     */
    public static function storageThresholds(): array
    {
        return [
            'warning' => (int) PanelSettings::get('storage_warning_percent'),
            'critical' => (int) PanelSettings::get('storage_critical_percent'),
        ];
    }

    /**
     * The space of the nodes' storages as the last sync read it: totals, the
     * room left on each node, and each storage with the panel's servers whose
     * disk it holds. A shared storage is listed by every node that reaches it,
     * so it counts once per cluster, and so do storages of one file system;
     * the nodes' own room counts only their
     * local storages. Physical disks add up their raw size, which says nothing
     * of RAID or ZFS redundancy.
     *
     * @return array{totals: array<string, mixed>, nodes: list<array<string, mixed>>, storages: list<array<string, mixed>>}
     */
    public function storage(): array
    {
        $nodeIds = $this->nodes->modelKeys();
        $storages = Storage::query()->whereIn('node_id', $nodeIds)->orderBy('name')->get();
        $servers = Server::query()->occupying()->whereIn('storage_id', $storages->modelKeys())
            ->selectRaw('storage_id, count(*) as servers, sum(disk_mib) as disk_mib')
            ->groupBy('storage_id')->get()->keyBy('storage_id');
        $disks = NodeDisk::query()->whereIn('node_id', $nodeIds)->where('is_present', true)->get();
        $nodes = $this->nodes->keyBy('id');

        // One entry per local storage, one per shared storage of a cluster.
        $listed = [];
        $clusterOf = [];
        foreach ($storages as $storage) {
            $node = $nodes->get($storage->node_id);
            if ($node === null) {
                continue;
            }
            $key = $storage->is_shared ? "shared:{$node->cluster_id}:{$storage->name}" : "local:{$storage->id}";
            $clusterOf[$key] = $node->cluster_id;
            $row = $servers->get($storage->id);
            $count = (int) ($row?->getAttribute('servers') ?? 0);
            $mib = (int) ($row?->getAttribute('disk_mib') ?? 0);

            if (isset($listed[$key])) {
                $listed[$key]['server_count'] += $count;
                $listed[$key]['allocated_bytes'] += $mib * 1024 * 1024;
                // The figures of a node that reads it, when the first could not.
                if (! $listed[$key]['is_available'] && $storage->is_available) {
                    $listed[$key] = [...$listed[$key], ...self::space($storage)];
                }

                // Its health as the node that sees it worst (one node may have lost it).
                if ($storage->health->isWorseThan($listed[$key]['health'])) {
                    $listed[$key]['health'] = $storage->health;
                    $listed[$key]['health_problems'] = $storage->health_problems ?? [];
                }

                continue;
            }

            $listed[$key] = [
                'id' => $storage->id,
                'name' => $storage->name,
                'type' => $storage->type,
                'is_shared' => $storage->is_shared,
                'node' => $storage->is_shared ? null : ['uuid' => $node->uuid, 'name' => $node->name],
                'cluster' => $node->cluster->name,
                ...self::space($storage),
                'health' => $storage->health,
                'health_problems' => $storage->health_problems ?? [],
                'metadata_used_bytes' => $storage->metadata_used_bytes,
                'metadata_total_bytes' => $storage->metadata_total_bytes,
                'disk_backing' => $storage->disk_backing,
                'disk_devpaths' => $storage->disk_devpaths ?? [],
                'disk_guessed' => $storage->disk_guessed,
                'server_count' => $count,
                'same_as' => null,
                'allocated_bytes' => $mib * 1024 * 1024,
            ];
        }

        // Storages of one file system (a directory storage on the root file
        // system next to `local`, an NFS export of a node's disk) report the
        // same size and use to the byte: their space counts once.
        // Local storages are only matched on their own node (two fresh, equally
        // sized disks of two nodes are two disks), and come first, so a shared
        // storage on a node's disk never takes that node's room. An empty
        // storage (nothing used yet) is never taken for another.
        $counted = [];
        $seen = [];
        foreach ([false, true] as $sharedPass) {
            foreach ($listed as $key => $storage) {
                if ($storage['is_shared'] !== $sharedPass || ! $storage['is_available'] || $storage['total_bytes'] === null) {
                    continue;
                }
                $cluster = $clusterOf[$key];
                $size = "{$storage['total_bytes']}:{$storage['used_bytes']}";
                $matchable = ($storage['used_bytes'] ?? 0) > 0;
                $own = $storage['is_shared'] ? null : ($storage['node']['uuid'] ?? '');
                $match = $matchable ? ($own !== null ? ($seen["{$cluster}:{$own}:{$size}"] ?? null) : ($seen["{$cluster}:*:{$size}"] ?? null)) : null;

                if ($match !== null) {
                    $listed[$key]['same_as'] = $match;

                    continue;
                }

                if ($matchable) {
                    $seen["{$cluster}:{$own}:{$size}"] ??= $storage['name'];
                    // A shared storage may be the same file system as any node's local one.
                    $seen["{$cluster}:*:{$size}"] ??= $storage['name'];
                }
                $counted[$key] = $storage;
            }
        }
        $total = array_sum(array_column($counted, 'total_bytes'));
        $used = array_sum(array_column($counted, 'used_bytes'));

        $perNode = [];
        foreach ($this->nodes as $node) {
            $own = array_filter($counted, fn (array $storage) => ! $storage['is_shared'] && ($storage['node']['uuid'] ?? null) === $node->uuid);
            $nodeDisks = $disks->where('node_id', $node->id);
            $perNode[] = [
                'uuid' => $node->uuid,
                'name' => $node->name,
                'cluster' => $node->cluster->name,
                'status' => $node->status->value,
                'total_bytes' => array_sum(array_column($own, 'total_bytes')),
                'used_bytes' => array_sum(array_column($own, 'used_bytes')),
                'disks' => $nodeDisks->count(),
                'disk_bytes' => (int) $nodeDisks->sum('size_bytes'),
            ];
        }

        // Fullest first, so what needs room is on top.
        $list = array_values($listed);
        usort($list, fn (array $a, array $b) => self::fill($b) <=> self::fill($a) ?: strcmp((string) $a['name'], (string) $b['name']));

        return [
            'totals' => [
                'storages' => count($list),
                'total_bytes' => $total,
                'used_bytes' => $used,
                'free_bytes' => max(0, $total - $used),
                'servers' => array_sum(array_column($list, 'server_count')),
                'allocated_bytes' => array_sum(array_column($list, 'allocated_bytes')),
                'disks' => $disks->count(),
                'disk_bytes' => (int) $disks->sum('size_bytes'),
                'disk_health' => StorageHealth::worst($disks->pluck('health'))->value,
                'hottest_celsius' => $disks->max('temperature_celsius'),
            ],
            'nodes' => $perNode,
            'storages' => $list,
        ];
    }

    /**
     * The panel's servers whose disk is on one of the storages, by storage.
     *
     * @param  array<array-key, int|string>  $storageIds
     * @return array<int, list<array{uuid: string, hostname: string, status: string, disk_bytes: int}>>
     */
    public static function serversOn(array $storageIds): array
    {
        $byStorage = [];
        $servers = Server::query()->occupying()->whereIn('storage_id', $storageIds)
            ->orderBy('hostname')->get(['uuid', 'hostname', 'status', 'disk_mib', 'storage_id']);

        foreach ($servers as $server) {
            $byStorage[(int) $server->storage_id][] = [
                'uuid' => $server->uuid,
                'hostname' => $server->hostname,
                'status' => $server->status->value,
                'disk_bytes' => $server->disk_mib * 1024 * 1024,
            ];
        }

        return $byStorage;
    }

    /**
     * @return array{is_available: bool, total_bytes: int|null, used_bytes: int|null}
     */
    private static function space(Storage $storage): array
    {
        return ['is_available' => $storage->is_available, 'total_bytes' => $storage->total_bytes, 'used_bytes' => $storage->used_bytes];
    }

    /**
     * @param  array<string, mixed>  $storage
     */
    private static function fill(array $storage): float
    {
        return is_int($storage['total_bytes']) && $storage['total_bytes'] > 0 && is_int($storage['used_bytes'])
            ? $storage['used_bytes'] / $storage['total_bytes']
            : -1.0;
    }

    /**
     * One node's physical disks with their temperature (docs/adr/0059 §2).
     *
     * @return list<array<string, mixed>>
     */
    public static function disks(Node $node): array
    {
        return array_values($node->disks()->orderBy('devpath')->get()->map(fn (NodeDisk $disk) => [
            'id' => $disk->id,
            'devpath' => $disk->devpath,
            'model' => $disk->model,
            'serial' => $disk->serial,
            'type' => $disk->type,
            'size_bytes' => $disk->size_bytes,
            'used' => $disk->used,
            'smart' => $disk->smart,
            'wearout' => $disk->wearout,
            'temperature_celsius' => $disk->temperature_celsius,
            'health' => $disk->health->value,
            'health_problems' => $disk->health_problems,
            'is_present' => $disk->is_present,
        ])->all());
    }

    /**
     * @param  array<string, mixed>  $bucket
     */
    private static function weigh(array &$bucket, string $key, mixed $value, int $weight): void
    {
        if (! is_numeric($value)) {
            return;
        }

        /** @var array{0: float, 1: float} $pair */
        $pair = $bucket[$key] ?? [0.0, 0.0];
        $bucket[$key] = [$pair[0] + (float) $value * $weight, $pair[1] + $weight];
    }
}

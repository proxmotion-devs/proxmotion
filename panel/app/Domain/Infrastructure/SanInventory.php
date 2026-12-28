<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Enums\StorageHealth;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\SanLun;
use App\Models\SanSession;
use App\Proxmox\Data\SanLunInfo;
use App\Proxmox\Data\SanSessionInfo;
use App\Proxmox\Data\StorageConfig;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The SAN LUNs and iSCSI sessions of a cluster's nodes (docs/adr/0105).
 * Read only: the panel never logs in to a target, rescans or changes multipath.
 */
final class SanInventory
{
    /** The first Proxmox VE with GET /nodes/{node}/san. */
    private const string SINCE = '9.3';

    public static function supported(Node $node): bool
    {
        return preg_match('~^(\d+\.\d+)~', (string) ($node->system['manager'] ?? ''), $matches) === 1
            && version_compare($matches[1], self::SINCE, '>=');
    }

    /**
     * @param  array<string, Node>  $nodes  the online nodes by name
     * @param  array<string, StorageConfig>|null  $configs
     * @return list<array{0: string, 1?: array<string, string|int>}> what got worse, once per LUN
     */
    public static function read(ProxmoxClient $client, array $nodes, ?array $configs, StorageHealthCheck $check): array
    {
        $read = [];
        /** @var array<int, StorageHealth> $before */
        $before = [];

        foreach ($nodes as $node) {
            if (! self::isDue($node)) {
                continue;
            }

            try {
                $luns = $client->nodes()->sanLuns($node->name);
                $sessions = $client->nodes()->sanSessions($node->name);
            } catch (ProxmoxException) {
                // What was known stays. Tried again at the next sync.
                Cache::forget(self::key($node));

                continue;
            }

            $before += self::store($node, $luns, $sessions);
            $node->forceFill(['san_read_at' => now()])->save();
            $read[$node->id] = $node;
        }

        if ($read === []) {
            return [];
        }

        if ($configs !== null) {
            self::expect($read, $configs);
        }

        return self::judge($read, $before, $check);
    }

    /** The nodes of a cluster with a SAN are read at every sync, others as seldom as their disks. */
    private static function isDue(Node $node): bool
    {
        if (! self::supported($node)) {
            return false;
        }

        return Cache::add(self::key($node), true, now()->addMinutes(StorageHealthCollector::diskIntervalMinutes()))
            || SanLun::query()->whereRelation('node', 'cluster_id', $node->cluster_id)->exists()
            || SanSession::query()->whereRelation('node', 'cluster_id', $node->cluster_id)->exists();
    }

    private static function key(Node $node): string
    {
        return "storage-health:san:{$node->id}";
    }

    /**
     * @param  list<SanLunInfo>  $luns
     * @param  list<SanSessionInfo>  $sessions
     * @return array<int, StorageHealth> the health of the known LUNs before this reading
     */
    private static function store(Node $node, array $luns, array $sessions): array
    {
        return DB::transaction(function () use ($node, $luns, $sessions): array {
            $existing = SanLun::query()->where('node_id', $node->id)->lockForUpdate()->get()
                ->keyBy(fn (SanLun $lun): string => strtolower($lun->wwid));
            $before = $existing->mapWithKeys(fn (SanLun $lun): array => [$lun->id => $lun->health])->all();
            $seen = [];

            foreach ($luns as $info) {
                $key = strtolower($info->wwid);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $lun = $existing->pull($key) ?? new SanLun;
                // Without a working path Proxmox cannot tell what is on the LUN: keep what was.
                $dark = $lun->exists && $info->active === 0;
                $lun->forceFill([
                    'node_id' => $node->id,
                    'wwid' => $info->wwid,
                    'devpath' => $info->devpath,
                    'transport' => $info->transport,
                    'vendor' => $info->vendor,
                    'model' => $info->model,
                    'serial' => $info->serial,
                    'size_bytes' => $info->sizeBytes,
                    'alias' => $info->alias,
                    'multipath' => $info->multipath,
                    'usage' => $info->usage,
                    'in_use' => $info->inUse || ($dark && $lun->in_use),
                    'detail' => $info->detail,
                    'volume_group' => $info->volumeGroup ?? ($dark ? $lun->volume_group : null),
                    'storage' => $info->storage ?? ($dark ? $lun->storage : null),
                    'target' => $info->target,
                    'unit' => $info->unit,
                    'paths_active' => $info->active,
                    'paths_expected' => $info->expected,
                    'paths_total' => $info->total,
                    'paths' => $info->paths,
                    'state' => $info->state,
                    'expected_by' => null,
                    'is_present' => true,
                    'missing_since' => null,
                ])->save();
            }

            foreach ($existing as $lun) {
                if (! $lun->is_present) {
                    continue;
                }
                if (! $lun->in_use) {
                    // Nothing on this node used it: removed on purpose, most likely.
                    $lun->delete();

                    continue;
                }
                $lun->forceFill(['is_present' => false, 'missing_since' => now()])->save();
                AuditLog::record('san_lun.missing', null, $node, ['wwid' => $lun->wwid, 'storage' => $lun->storage]);
            }

            self::storeSessions($node, $sessions);

            return $before;
        });
    }

    /** @param  list<SanSessionInfo>  $sessions */
    private static function storeSessions(Node $node, array $sessions): void
    {
        $existing = SanSession::query()->where('node_id', $node->id)->get()
            ->keyBy(fn (SanSession $session): string => strtolower("{$session->target}\0{$session->portal}"));
        $seen = [];

        foreach ($sessions as $info) {
            $key = strtolower("{$info->target}\0{$info->portal}");
            // Several sessions of one portal count as its best one.
            if (isset($seen[$key]) && ($seen[$key]->state === 'logged-in' || $info->state !== 'logged-in')) {
                continue;
            }

            $session = $seen[$key] ?? $existing->pull($key) ?? new SanSession;
            $session->forceFill([
                'node_id' => $node->id,
                'target' => $info->target,
                'portal' => $info->portal,
                'state' => $info->state,
                'storage' => $info->storage,
                'lun_count' => $info->lunCount,
            ])->save();
            $seen[$key] = $session;
        }

        SanSession::query()->whereKey($existing->modelKeys())->delete();
    }

    /**
     * A shared LVM storage needs its LUNs on every node it is allowed on. A node
     * that does not see one gets a row that says so.
     *
     * @param  array<int, Node>  $nodes  the nodes just read
     * @param  array<string, StorageConfig>  $configs
     */
    private static function expect(array $nodes, array $configs): void
    {
        $all = SanLun::query()->whereIn('node_id', Node::query()->whereIn('cluster_id', array_column($nodes, 'cluster_id'))->select('id'))->get();
        $byNode = $all->groupBy('node_id');
        /** @var array<int, array<string, string>> $wanted storage names by node and WWID */
        $wanted = [];

        foreach ($configs as $config) {
            if ($config->type !== 'lvm' || ! $config->shared || $config->disabled || $config->volumeGroup === null) {
                continue;
            }

            $wwids = $all->where('volume_group', $config->volumeGroup)->pluck('wwid')->unique();
            foreach ($nodes as $node) {
                if ($config->nodes === [] || in_array($node->name, $config->nodes, true)) {
                    foreach ($wwids as $wwid) {
                        $wanted[$node->id][$wwid] = $config->name;
                    }
                }
            }
        }

        foreach ($nodes as $node) {
            $rows = ($byNode->get($node->id) ?? new Collection)->keyBy('wwid');

            foreach ($wanted[$node->id] ?? [] as $wwid => $storage) {
                $row = $rows->pull($wwid);
                if ($row?->is_present) {
                    continue;
                }
                ($row ?? new SanLun)->forceFill([
                    'node_id' => $node->id, 'wwid' => (string) $wwid, 'expected_by' => $storage,
                    'is_present' => false, 'missing_since' => $row->missing_since ?? now(),
                ])->save();
            }

            foreach ($rows as $row) {
                if ($row->is_present) {
                    continue;
                }
                // No storage needs it here any more. A LUN the node once used stays until it is forgotten.
                $row->devpath === null ? $row->delete() : $row->forceFill(['expected_by' => null])->save();
            }
        }
    }

    /**
     * @param  array<int, Node>  $nodes
     * @param  array<int, StorageHealth>  $before
     * @return list<array{0: string, 1?: array<string, string|int>}>
     */
    private static function judge(array $nodes, array $before, StorageHealthCheck $check): array
    {
        $groups = [];

        foreach (SanLun::query()->whereIn('node_id', array_keys($nodes))->orderBy('wwid')->get() as $lun) {
            [$health, $problems] = $check->lun($lun);
            $lun->forceFill(['health' => $health, 'health_problems' => $problems])->save();

            if ($health->isWorseThan($before[$lun->id] ?? StorageHealth::Unknown)) {
                $key = $lun->wwid.json_encode($problems);
                $groups[$key] ??= ['label' => $lun->label(), 'problems' => $problems, 'nodes' => []];
                $groups[$key]['nodes'][] = $lun->node_id;
            }
        }

        $lines = [];
        foreach ($groups as $group) {
            $scope = ['network_nodes' => implode(',', $group['nodes'])];
            $lines[] = count($group['nodes']) === 1
                ? ['LUN :lun on node :node:', ['lun' => $group['label'], 'node' => $nodes[$group['nodes'][0]]->name, ...$scope]]
                : ['LUN :lun (nodes: :count):', ['lun' => $group['label'], 'count' => count($group['nodes']), ...$scope]];
            foreach ($group['problems'] as $problem) {
                $lines[] = [$problem['message'], [...$problem['replace'], ...$scope]];
            }
        }

        return $lines;
    }
}

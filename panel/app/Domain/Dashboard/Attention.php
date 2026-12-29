<?php

declare(strict_types=1);

namespace App\Domain\Dashboard;

use App\Domain\Access\AccessScope;
use App\Domain\Capacity\CapacityForecasts;
use App\Domain\Errors\ErrorCatalog;
use App\Domain\Extensions\DeviceInventory;
use App\Domain\Installation\ComponentChecks;
use App\Domain\Installation\HostAdvisories;
use App\Domain\Installation\PanelUpdates;
use App\Domain\Settings\PanelSettings;
use App\Enums\NodeStatus;
use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Enums\StorageHealth;
use App\Enums\TaskStatus;
use App\Models\BackupJob;
use App\Models\Cluster;
use App\Models\DashboardDismissal;
use App\Models\ErrorGroup;
use App\Models\ExtensionDevice;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\PanelBackup;
use App\Models\SanLun;
use App\Models\Server;
use App\Models\ServerDrift;
use App\Models\Storage;
use App\Models\Task;
use App\Models\UsageViolation;
use App\Models\User;
use App\Support\Time\PanelTime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The panel's alerts, shown by the bell in every admin page's header and the
 * dashboard's banner (docs/adr/0059 §5). Each item counts its things as a
 * signature (which tasks, which storages and how healthy…). An administrator
 * may ignore an item; it comes back once its signature changes, so a new
 * problem is never hidden by an older one being ignored.
 */
final class Attention
{
    /** The items, most urgent first. */
    public const array ITEMS = ['nodes-offline', 'failed-tasks', 'servers-error', 'storage', 'memory', 'iowait', 'ip-pool', 'forecast', 'clusters-failing', 'drift', 'usage', 'backup-jobs', 'panel-backup', 'panel-update', 'vulnerabilities', 'host-software', 'devices', 'errors'];

    /** How many things of an item are named. */
    private const int SUBJECTS = 5;

    /**
     * @return array<string, string|null> the signature per item, null when it counts nothing
     */
    public function signatures(User $user): array
    {
        return array_map(fn (?array $item) => $item['signature'] ?? null, [...$this->scan(), 'devices' => self::devices($user), 'errors' => self::errors($user), 'vulnerabilities' => self::vulnerabilities($user), 'host-software' => self::hostSoftware($user)]);
    }

    /**
     * The items that count something, with whether this administrator ignores them.
     *
     * @return list<array{key: string, level: 'critical'|'warning', count: int, value: int|null, href: string|null, subjects: list<array{name: string, detail: string|null, href: string|null}>, dismissed: bool}>
     */
    public function items(User $user): array
    {
        $scan = app()->runningUnitTests()
            ? $this->scan()
            // Scanned once per resource scope (docs/adr/0067 §2.4).
            : Cache::remember('dashboard.attention.scan.'.self::scopeKey(), 15, fn (): array => $this->scan());
        // Which errors are resolved differs per administrator, so they are never in the shared scan.
        $scan['vulnerabilities'] = self::vulnerabilities($user);
        $scan['host-software'] = self::hostSoftware($user);
        $scan['devices'] = self::devices($user);
        $scan['errors'] = self::errors($user);
        $dismissed = $this->dismissed($user, array_map(fn (?array $item) => $item['signature'] ?? null, $scan));
        $items = [];

        foreach ($scan as $key => $item) {
            if ($item === null) {
                continue;
            }

            unset($item['signature']);
            $items[] = ['key' => $key, ...$item, 'dismissed' => in_array($key, $dismissed, true)];
        }

        return $items;
    }

    /**
     * @return array<string, array{signature: string, level: 'critical'|'warning', count: int, value: int|null, href: string|null, subjects: list<array{name: string, detail: string|null, href: string|null}>}|null>
     */
    private function scan(): array
    {
        $update = app(PanelUpdates::class)->available();
        $online = fn ($query) => $query->withoutTrashed()->where('status', NodeStatus::Online);
        $unhealthy = [StorageHealth::Warning->value, StorageHealth::Critical->value];
        $live = Overview::for()->live()['nodes'];
        $memoryAlert = (int) PanelSettings::get('alert_memory_percent');
        $node = fn (array $row, string $detail) => ['name' => $row['name'], 'detail' => $detail, 'href' => route('admin.nodes.show', $row['uuid'])];

        $failed = Task::query()->inScope()->where('status', TaskStatus::Failed)->where('finished_at', '>=', now()->subDay())
            ->with('server:id,uuid,hostname')->latest('finished_at')->get(['id', 'server_id', 'error', 'finished_at']);
        $errors = Server::query()->inScope()->where('status', ServerStatus::Error)->latest('id')->get(['id', 'uuid', 'hostname']);
        $clusters = Cluster::query()->inScope()->whereNotNull('last_sync_error')->get(['id', 'uuid', 'name', 'last_sync_error']);
        $offline = Node::query()->inScope()->where('status', '!=', NodeStatus::Online)->get(['id', 'uuid', 'name', 'status']);
        $storages = Storage::query()->inScope()->whereIn('health', $unhealthy)->whereHas('node', $online)->with('node:id,uuid,name,cluster_id')->get(['id', 'name', 'health', 'node_id', 'is_shared', 'type'])
            // A shared storage has a row per node but counts once per cluster: as the node
            // that sees it worst, so a critical outage on one node is never hidden.
            ->sortByDesc(fn (Storage $storage) => $storage->health->rank())
            ->unique(fn (Storage $storage) => ($storage->is_shared || $storage->isNetworkShare()) ? "{$storage->node->cluster_id}:{$storage->name}" : "id:{$storage->id}");
        $disks = NodeDisk::query()->inScope()->whereIn('health', $unhealthy)->whereHas('node', $online)->with('node:id,uuid,name')->get(['id', 'devpath', 'health', 'node_id']);
        $luns = SanLun::query()->inScope()->whereIn('health', $unhealthy)->whereHas('node', $online)->with('node:id,name,cluster_id')
            ->get(['id', 'wwid', 'alias', 'health', 'node_id'])
            // One LUN counts once per cluster, by the node that sees it worst.
            ->sortByDesc(fn (SanLun $lun) => $lun->health->rank())
            ->unique(fn (SanLun $lun) => "{$lun->node->cluster_id}:".strtolower($lun->wwid));
        $violations = UsageViolation::query()->open()
            ->whereHas('server', fn ($query) => $query->inScope()->whereIn('status', [ServerStatus::Active, ServerStatus::Suspended]))
            ->with('server:id,uuid,hostname')->latest('id')->get();
        $backupJobs = BackupJob::query()->inScope()->needsAttention()->with('cluster:id,name')->get(['id', 'cluster_id', 'external_id', 'name', 'kind', 'health', 'last_failure_at']);
        $drifts = ServerDrift::query()->inScope()->visible()->pluck('id');
        // A failed scheduled or pre-update panel backup, until a backup succeeds (docs/adr/0068 §5).
        $backupFailed = PanelBackup::query()->whereIn('kind', ['scheduled', 'pre_update'])->where('status', 'failed')->latest('id')->first();
        $backupFailed = $backupFailed !== null && ! PanelBackup::query()->succeeded()->where('id', '>', $backupFailed->id)->exists() ? $backupFailed : null;
        $memory = array_values(array_filter($live, fn (array $row) => $row['memory_total'] > 0 && $memoryAlert <= $row['memory_used'] / $row['memory_total'] * 100));
        $iowait = array_values(array_filter($live, fn (array $row) => $row['iowait_alert']));
        $ip = Overview::ipAddresses();
        $ipFull = $ip['percent'] !== null && $ip['percent'] >= $ip['critical'];
        $critical = $storages->contains(fn (Storage $storage) => $storage->health === StorageHealth::Critical)
            || $disks->contains(fn (NodeDisk $disk) => $disk->health === StorageHealth::Critical)
            || $luns->contains(fn (SanLun $lun) => $lun->health === StorageHealth::Critical);

        return [
            'nodes-offline' => self::item($offline->map(fn (Node $row) => $row->id), 'critical', route('admin.clusters.index'),
                $offline->map(fn (Node $row) => ['name' => $row->name, 'detail' => $row->status->value, 'href' => route('admin.nodes.show', $row)])),
            'failed-tasks' => self::item($failed->pluck('id'), 'critical', null,
                $failed->map(fn (Task $task) => ['name' => $task->server->hostname, 'detail' => $task->error === null ? null : Str::limit($task->error, 120), 'href' => route('admin.servers.show', $task->server)])),
            'servers-error' => self::item($errors->pluck('id'), 'critical', route('admin.servers.index', ['status' => 'error']),
                $errors->map(fn (Server $server) => ['name' => $server->hostname, 'detail' => null, 'href' => route('admin.servers.show', $server)])),
            'storage' => self::item([
                ...$storages->map(fn (Storage $storage) => "s{$storage->id}:{$storage->health->value}"),
                ...$disks->map(fn (NodeDisk $disk) => "d{$disk->id}:{$disk->health->value}"),
                ...$luns->map(fn (SanLun $lun) => "l{$lun->id}:{$lun->health->value}"),
            ], $critical ? 'critical' : 'warning', route('admin.storage.index'), [
                ...$storages->map(fn (Storage $storage) => ['name' => "{$storage->name} · {$storage->node->name}", 'detail' => $storage->health->value, 'href' => $storage->isNetworkShare()
                    ? route('admin.network-storages.index', ['search' => $storage->name])
                    : route('admin.nodes.show', $storage->node)]),
                ...$disks->map(fn (NodeDisk $disk) => ['name' => "{$disk->devpath} · {$disk->node->name}", 'detail' => $disk->health->value, 'href' => route('admin.nodes.show', $disk->node)]),
                ...$luns->map(fn (SanLun $lun) => ['name' => "{$lun->label()} · {$lun->node->name}", 'detail' => $lun->health->value, 'href' => route('admin.san.index', ['search' => $lun->wwid])]),
            ]),
            'memory' => self::item(array_map(fn (array $row) => $row['uuid'], $memory), 'warning', null,
                array_map(fn (array $row) => $node($row, (int) round($row['memory_used'] / $row['memory_total'] * 100).'%'), $memory)),
            'iowait' => self::item(array_map(fn (array $row) => $row['uuid'], $iowait), 'warning', null,
                array_map(fn (array $row) => $node($row, round((float) $row['iowait'], 1).'%'), $iowait)),
            'ip-pool' => $ipFull ? self::item([(string) $ip['percent']], 'warning', route('admin.ip-pools.index'), [], (int) $ip['percent']) : null,
            'forecast' => $this->forecast(),
            'clusters-failing' => self::item($clusters->pluck('id'), 'warning', route('admin.clusters.index'),
                $clusters->map(fn (Cluster $cluster) => ['name' => $cluster->name, 'detail' => Str::limit((string) $cluster->last_sync_error, 120), 'href' => route('admin.clusters.show', $cluster)])),
            'drift' => self::item($drifts, 'warning', route('admin.drifts.index'), []),
            // Another failed run is a new problem.
            'backup-jobs' => self::item($backupJobs->map(fn (BackupJob $job) => "{$job->id}:{$job->health->value}:".($job->kind === BackupJob::BACKUP ? $job->last_failure_at?->getTimestamp() : '')),
                $backupJobs->contains(fn (BackupJob $job) => $job->health === StorageHealth::Critical) ? 'critical' : 'warning', route('admin.backup-jobs.index', ['state' => 'attention']),
                $backupJobs->map(fn (BackupJob $job) => ['name' => "{$job->label()} · {$job->cluster->name}", 'detail' => $job->health->value, 'href' => route('admin.backup-jobs.index', ['kind' => $job->kind, 'state' => 'attention'])])),
            'panel-backup' => $backupFailed === null ? null : self::item([$backupFailed->id], 'warning', route('admin.panel-backups.index'),
                [['name' => $backupFailed->created_at === null ? '' : PanelTime::local($backupFailed->created_at)->toDateTimeString(), 'detail' => Str::limit((string) __($backupFailed->error['key'] ?? '', $backupFailed->error['replace'] ?? []), 120), 'href' => route('admin.panel-backups.index')]]),
            'panel-update' => $update === null ? null : self::item([$update], 'warning', route('admin.updates.index'),
                [['name' => $update, 'detail' => null, 'href' => route('admin.updates.index')]]),
            'usage' => self::item($violations->pluck('id'), 'warning', null,
                $violations->map(fn (UsageViolation $violation) => ['name' => $violation->server->hostname, 'detail' => $violation->kind->label(), 'href' => route('admin.servers.show', $violation->server)])),
        ];
    }

    /**
     * The errors of the error center this administrator has not resolved
     * (docs/adr/0073 §5), without what other items count already: failed
     * tasks, clusters that failed to sync and panel backups.
     *
     * @return array{signature: string, level: 'critical'|'warning', count: int, value: int|null, href: string|null, subjects: list<array{name: string, detail: string|null, href: string|null}>}|null
     */
    private static function errors(User $user): ?array
    {
        if (! $user->hasPermission(Permission::ErrorsView)) {
            return null;
        }

        $groups = ErrorGroup::query()->visibleTo($user)->unresolvedFor($user)
            ->whereNull('recovered_at')
            ->whereNotIn('source', ['task', 'sync', 'panel_backup'])
            ->latest('last_seen_at')->limit(100)
            ->select(['id', 'uuid', 'code', 'severity', 'parameters', 'subject_label', 'opened_generation'])
            ->selectSub(DB::table('error_resolutions')->select('generation')
                ->whereColumn('error_group_id', 'error_groups.id')->where('user_id', $user->id), 'resolved_generation')
            ->get();
        // Repeats change nothing; an error that comes back after it recovered or was resolved does.
        $signed = $groups->map(fn (ErrorGroup $group): string => implode(':', [$group->id, $group->opened_generation, (int) $group->getAttribute('resolved_generation')]));

        return self::item($signed, $groups->contains('severity', 'critical') ? 'critical' : 'warning', route('admin.errors.index'),
            $groups->take(self::SUBJECTS)->map(fn (ErrorGroup $group): array => [
                'name' => (string) __(ErrorCatalog::entry($group->errorCode())['title'], $group->parameters ?? []),
                'detail' => $group->subject_label,
                'href' => route('admin.errors.show', $group),
            ]));
    }

    /** @return array{signature: string, level: 'critical'|'warning', count: int, value: int|null, href: string|null, subjects: list<array{name: string, detail: string|null, href: string|null}>}|null */
    private static function devices(User $user): ?array
    {
        if (! $user->hasPermission(Permission::ExtensionsView)) {
            return null;
        }

        $ids = ExtensionDevice::query()->inScope()->needsAttention()->pluck('id');
        if ($ids->isEmpty()) {
            return null;
        }
        $devices = DeviceInventory::ordered()->needsAttention()->limit(self::SUBJECTS)->get();

        return self::item($ids, $devices->first()?->health === StorageHealth::Critical ? 'critical' : 'warning',
            route('admin.devices.index'), $devices->map(fn (ExtensionDevice $device): array => [
                'name' => $device->name,
                'detail' => $device->health->rank() > 0 ? $device->health->value : 'Cannot be read',
                'href' => route('admin.extensions.devices.show', [$device->extension, $device]),
            ]));
    }

    /** @return array{signature: string, level: 'critical'|'warning', count: int, value: int|null, href: string|null, subjects: list<array{name: string, detail: string|null, href: string|null}>}|null */
    private static function vulnerabilities(User $user): ?array
    {
        if (! $user->hasPermission(Permission::UpdatesManage)) {
            return null;
        }
        $rows = app(ComponentChecks::class)->serious();
        $url = route('admin.updates.index');

        return self::item(array_column($rows, 'id'), 'critical', $url, array_map(static fn (array $row): array => [
            'name' => $row['id'], 'detail' => $row['packages'][0]['name'], 'href' => $url,
        ], $rows));
    }

    /**
     * Serious advisories that apply to the software the panel runs on, and
     * software its makers no longer support (docs/adr/0095). What only may
     * apply (distribution packages with backported fixes) is never an alert.
     *
     * @return array{signature: string, level: 'critical'|'warning', count: int, value: int|null, href: string|null, subjects: list<array{name: string, detail: string|null, href: string|null}>}|null
     */
    private static function hostSoftware(User $user): ?array
    {
        if (! $user->hasPermission(Permission::UpdatesManage)) {
            return null;
        }

        $rows = app(HostAdvisories::class)->serious();
        $url = route('admin.updates.index');

        return self::item(array_column($rows, 'key'), array_filter($rows, static fn (array $row): bool => $row['critical']) === [] ? 'warning' : 'critical', $url, array_map(static fn (array $row): array => [
            'name' => $row['name'], 'detail' => $row['detail'] === null ? null : (string) __($row['detail']), 'href' => $url,
        ], $rows));
    }

    /**
     * What is forecast to be full within the days of Panel settings, with at
     * least medium confidence (docs/adr/0094 §4). What is full already has
     * alerts of its own.
     *
     * @return array{signature: string, level: 'critical'|'warning', count: int, value: int|null, href: string|null, subjects: list<array{name: string, detail: string|null, href: string|null}>}|null
     */
    private function forecast(): ?array
    {
        $days = (int) PanelSettings::get('alert_forecast_days');

        if ($days <= 0) {
            return null;
        }

        $soon = array_values(array_filter(app(CapacityForecasts::class)->visible(), fn (array $row) => $row['forecast']->daysLeft !== null
            && $row['forecast']->daysLeft <= $days && $row['forecast']->confidence !== 'low'));

        return self::item(array_map(fn (array $row) => "{$row['forecast']->resource->value}:{$row['forecast']->subjectId}", $soon), 'warning', route('admin.reports.show', 'forecast'),
            array_map(fn (array $row) => [
                'name' => "{$row['name']} · ".__($row['forecast']->resource->label()),
                'detail' => __('About :days days', ['days' => (string) $row['forecast']->daysLeft]),
                'href' => $row['url'],
            ], $soon));
    }

    private static function scopeKey(): string
    {
        $scope = AccessScope::current();

        return $scope->unrestricted ? 'all' : hash('xxh128', implode(',', $scope->nodes).'|'.implode(',', $scope->clusters).'|'.implode(',', $scope->locations));
    }

    /**
     * @param  iterable<mixed>  $signed
     * @param  'critical'|'warning'  $level
     * @param  iterable<array{name: string, detail: string|null, href: string|null}>  $subjects
     * @return array{signature: string, level: 'critical'|'warning', count: int, value: int|null, href: string|null, subjects: list<array{name: string, detail: string|null, href: string|null}>}|null
     */
    private static function item(iterable $signed, string $level, ?string $href, iterable $subjects, ?int $value = null): ?array
    {
        $signed = collect($signed);
        $signature = self::sign($signed);

        if ($signature === null) {
            return null;
        }

        return [
            'signature' => $signature,
            'level' => $level,
            'count' => $signed->count(),
            'value' => $value,
            'href' => $href,
            'subjects' => array_values(array_slice([...$subjects], 0, self::SUBJECTS)),
        ];
    }

    /**
     * The items this administrator ignores that still count the same things.
     *
     * @param  array<string, string|null>|null  $signatures
     * @return list<string>
     */
    public function dismissed(User $user, ?array $signatures = null): array
    {
        $signatures ??= $this->signatures($user);

        return array_values(DashboardDismissal::query()->where('user_id', $user->id)->get()
            ->filter(fn (DashboardDismissal $dismissal) => ($signatures[$dismissal->item] ?? null) === $dismissal->signature)
            ->map(fn (DashboardDismissal $dismissal) => $dismissal->item)
            ->all());
    }

    /**
     * Ignores an item as it is now; returns false when it counts nothing.
     */
    public function dismiss(User $user, string $item): bool
    {
        $signature = $this->signatures($user)[$item] ?? null;

        if ($signature === null) {
            return false;
        }

        DashboardDismissal::query()->updateOrInsert(
            ['user_id' => $user->id, 'item' => $item],
            ['signature' => $signature, 'created_at' => now(), 'updated_at' => now()],
        );

        return true;
    }

    public function restore(User $user, string $item): void
    {
        DashboardDismissal::query()->where('user_id', $user->id)->where('item', $item)->delete();
    }

    /**
     * @param  iterable<mixed>  $values
     */
    private static function sign(iterable $values): ?string
    {
        $values = collect($values)->map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '');

        if ($values->isEmpty()) {
            return null;
        }

        return hash('sha256', $values->sort()->implode(','));
    }
}

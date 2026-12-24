<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Notifications\AdminNotifier;
use App\Domain\Settings\PanelSettings;
use App\Enums\DriftType;
use App\Enums\GuestType;
use App\Enums\ServerStatus;
use App\Enums\SuspendMode;
use App\Enums\TaskStatus;
use App\Models\Cluster;
use App\Models\Server;
use App\Models\ServerDrift;
use App\Models\ServerMove;
use App\Models\Task;
use App\Models\TemplateCopy;
use App\Proxmox\Data\VmResource;
use Carbon\CarbonInterface;

/**
 * Compares a cluster's servers with the guests the sync just read from
 * Proxmox and records the differences (ADR 0005), with what FirewallChecker
 * found (docs/adr/0033). It makes no API calls and never repairs anything:
 * admins decide.
 */
final readonly class DriftDetector
{
    private const MIB = 1024 * 1024;

    /**
     * How much of a container's volume its file system may keep for itself, in per cent
     * (ext4's inode tables and journal: 3.5 % of 4 GiB on PVE 9.3.1, less of larger ones).
     */
    private const FILE_SYSTEM_OVERHEAD_PERCENT = 10;

    public function __construct(private AdminNotifier $notifier) {}

    /**
     * The disk size to compare with the server's. Proxmox lists the volume of a VM, but of a
     * running container the size of its file system, which is always a little smaller.
     */
    private function diskMib(Server $server, VmResource $vm): int
    {
        if ($vm->diskBytes === null) {
            return $server->disk_mib;
        }

        $listed = intdiv($vm->diskBytes, self::MIB);
        $smallest = intdiv($server->disk_mib * (100 - self::FILE_SYSTEM_OVERHEAD_PERCENT), 100);

        return $server->guest_type === GuestType::Lxc && $listed < $server->disk_mib && $listed >= $smallest
            ? $server->disk_mib
            : $listed;
    }

    /**
     * @param  list<VmResource>  $guests  the guests of the resource pool and the templates, from /cluster/resources (docs/adr/0071)
     * @param  FirewallCheck  $firewall  the VM firewalls looked at in this sync
     */
    public function detect(Cluster $cluster, array $guests, FirewallCheck $firewall = new FirewallCheck): void
    {
        $vms = [];

        foreach ($guests as $guest) {
            if (in_array($guest->type, ['qemu', 'lxc'], true) && ! $guest->template) {
                $vms[$guest->vmid] = $guest;
            }
        }

        $nodeNames = $cluster->nodes()->pluck('name', 'id');
        $findings = [];
        $skipped = [];
        $present = [];

        $servers = Server::query()
            ->where('cluster_id', $cluster->id)
            ->whereIn('status', [ServerStatus::Active, ServerStatus::Suspended])
            ->get();

        $busyServerIds = Task::query()
            ->whereIn('server_id', $servers->pluck('id'))
            ->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])
            ->pluck('server_id')
            // A move Proxmox made but the panel has not recorded, or one still settling:
            // the VM is elsewhere on purpose, and marking it missing would lock the server out.
            ->merge(ServerMove::unsettledServerIds($servers->pluck('id')->all()))
            ->flip();

        foreach ($servers as $server) {
            // A running task changes the VM on purpose; look again next time.
            if ($busyServerIds->has($server->id)) {
                $skipped[] = $server->id;

                continue;
            }

            $vm = $vms[$server->vmid] ?? null;
            $node = (string) ($nodeNames[$server->node_id] ?? '');

            if ($vm === null || $vm->type !== $server->guest_type->value) {
                $findings[] = [DriftType::MissingVm, $server->vmid, $server->id, ['hostname' => $server->hostname, 'node' => $node], null];

                continue;
            }

            $present[] = $server->id;

            if ($vm->node !== $node) {
                $findings[] = [DriftType::NodeMismatch, $server->vmid, $server->id, ['node' => $node], ['node' => $vm->node]];
            }

            // Its node does not report (offline, corosync or pvestatd): Proxmox lists the guest
            // as unknown with zeros, which says nothing about its resources or power state.
            if ($vm->status === null || $vm->status === 'unknown') {
                continue;
            }

            $expected = ['cpu_cores' => $server->cpu_cores, 'memory_mib' => $server->memory_mib, 'disk_mib' => $server->disk_mib];
            // New cores and memory that wait for a restart are not drift (ChangeResourcesPipeline).
            $actual = [
                'cpu_cores' => $server->reboot_required ? $server->cpu_cores : ($vm->cpus ?? $server->cpu_cores),
                'memory_mib' => $server->reboot_required || $vm->memoryBytes === null ? $server->memory_mib : intdiv($vm->memoryBytes, self::MIB),
                'disk_mib' => $this->diskMib($server, $vm),
            ];

            if ($expected !== $actual) {
                $findings[] = [DriftType::ResourceMismatch, $server->vmid, $server->id, $expected, $actual];
            }

            $shouldRun = $server->status === ServerStatus::Active;
            // A paused VM is listed as running; a restore or rollback may have left it stopped (docs/adr/0058).
            $paused = $server->status === ServerStatus::Suspended && $server->suspend_mode === SuspendMode::Pause;

            if (! $paused && ($vm->status === 'running') !== $shouldRun) {
                $findings[] = [DriftType::PowerMismatch, $server->vmid, $server->id, ['status' => $shouldRun ? 'running' : 'stopped'], ['status' => $vm->status]];
            }
        }

        if ($cluster->resource_pool !== null) {
            $known = [
                ...Server::query()->where('cluster_id', $cluster->id)->where('status', '!=', ServerStatus::Terminated)->pluck('vmid')->all(),
                // A server moving in (docs/adr/0037 §6).
                ...ServerMove::heldVmids($cluster),
                // A template copy before it is a template.
                ...TemplateCopy::heldVmids($cluster),
            ];

            foreach ($vms as $vm) {
                if ($vm->type === 'qemu' && $vm->pool === $cluster->resource_pool && ! in_array($vm->vmid, $known, true)) {
                    $findings[] = [DriftType::UnmanagedVm, $vm->vmid, null, null, ['name' => $vm->name, 'node' => $vm->node, 'status' => $vm->status]];
                }
            }
        }

        // Servers whose VM firewall was not looked at this time keep their firewall drift.
        $firewallUnchecked = array_values(array_diff($present, $firewall->checkedServerIds));

        $this->record($cluster, [...$findings, ...$firewall->findings], $skipped, $firewallUnchecked);
    }

    /**
     * @param  list<array{DriftType, int, int|null, array<string, mixed>|null, array<string, mixed>|null}>  $findings
     * @param  list<int>  $skippedServerIds
     * @param  list<int>  $firewallUncheckedIds
     */
    private function record(Cluster $cluster, array $findings, array $skippedServerIds, array $firewallUncheckedIds): void
    {
        $open = ServerDrift::query()
            ->where('cluster_id', $cluster->id)
            ->whereNull('resolved_at')
            ->get()
            ->keyBy(fn (ServerDrift $drift) => "{$drift->type->value}:{$drift->vmid}");
        $now = now();
        $seen = [];
        $new = 0;

        foreach ($findings as [$type, $vmid, $serverId, $expected, $actual]) {
            $key = "{$type->value}:{$vmid}";
            $seen[$key] = true;
            $drift = $open->get($key) ?? new ServerDrift;
            $new += $this->becomesVisible($drift, $type, $expected, $now) ? 1 : 0;

            $drift->forceFill([
                'cluster_id' => $cluster->id,
                'server_id' => $serverId,
                'vmid' => $vmid,
                'type' => $type,
                'expected' => $expected,
                'actual' => $actual,
                'first_seen_at' => $drift->exists ? $drift->first_seen_at : $now,
                'last_seen_at' => $now,
            ])->save();
        }

        foreach ($open as $key => $drift) {
            if ($drift->type === DriftType::FirewallMismatch && in_array($drift->server_id, $firewallUncheckedIds, true)) {
                continue;
            }

            if (! isset($seen[$key]) && ! in_array($drift->server_id, $skippedServerIds, true)) {
                $drift->resolve('gone');
            }
        }

        if ($new > 0) {
            $this->notifier->driftDetected($cluster, $new);
        }
    }

    /**
     * Whether administrators see the difference from now on: a server that was
     * shut down only after the grace period (ServerDrift::scopeVisible()).
     *
     * @param  array<string, mixed>|null  $expected
     */
    private function becomesVisible(ServerDrift $drift, DriftType $type, ?array $expected, CarbonInterface $now): bool
    {
        $grace = $type === DriftType::PowerMismatch && ($expected['status'] ?? null) === 'running'
            ? (int) PanelSettings::get('drift_stopped_grace_minutes')
            : 0;

        if (! $drift->exists) {
            return $grace === 0;
        }

        if ($grace === 0 || $drift->dismissed_at !== null) {
            return false;
        }

        $visibleFrom = $drift->first_seen_at->copy()->addMinutes($grace);

        return $visibleFrom->lessThanOrEqualTo($now) && $visibleFrom->greaterThan($drift->last_seen_at);
    }
}

<?php

declare(strict_types=1);

namespace App\Proxmox\Resources;

use App\Proxmox\Data\MigrationPreconditions;
use App\Proxmox\Data\RemoteEndpoint;
use App\Proxmox\Data\RrdPoint;
use App\Proxmox\Data\Upid;
use App\Proxmox\Data\VmStats;
use App\Proxmox\Data\VncProxyTicket;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use App\Proxmox\ProxmoxClient;
use SensitiveParameter;

/**
 * QEMU/KVM guests on one node.
 */
final readonly class QemuResource
{
    use GuestFirewall;

    public function __construct(
        private ProxmoxClient $client,
        private string $node,
    ) {}

    /**
     * Clone a template into a new VM: a full copy of its disks, or with
     * `full: false` a linked clone on the template's own storage (Proxmox
     * takes `storage` for full clones only, docs/adr/0027).
     */
    /**
     * @param  string|null  $format  of a full clone's disks on a file storage (raw, qcow2); null keeps Proxmox's choice
     */
    public function clone(int $templateVmid, int $newVmid, string $name, ?string $storage, ?string $pool, ?string $targetNode = null, bool $full = true, ?string $format = null, ?string $description = null): Upid
    {
        $params = array_filter([
            'newid' => $newVmid,
            'name' => $name,
            // Replaces the template's notes (VM.Clone and VM.Allocate cover it, PVE 9 clone_vm).
            'description' => $description,
            'full' => $full ? 1 : 0,
            'storage' => $full ? $storage : null,
            'format' => $full && $storage !== null ? $format : null,
            'pool' => $pool,
            'target' => $targetNode !== $this->node ? $targetNode : null,
        ], fn ($value) => $value !== null);

        return $this->upid($this->client->post($this->path($templateVmid, 'clone'), $params));
    }

    /**
     * Current configuration, or null when the VM doesn't exist on this node.
     *
     * @return array<string, mixed>|null
     */
    public function config(int $vmid): ?array
    {
        try {
            $data = $this->client->get($this->path($vmid, 'config'));
        } catch (ProxmoxRequestFailed $e) {
            if ($this->client->cluster()->isMissingGuest($vmid, $e)) {
                return null;
            }

            throw $e;
        }

        /** @var array<string, mixed> */
        return is_array($data) ? $data : [];
    }

    /**
     * Change configuration synchronously (PUT). Keys listed in $delete are removed.
     *
     * @param  array<string, scalar>  $params
     * @param  list<string>  $delete
     */
    public function updateConfig(int $vmid, #[SensitiveParameter] array $params, array $delete = []): void
    {
        if ($delete !== []) {
            $params['delete'] = implode(',', $delete);
        }

        $this->client->put($this->path($vmid, 'config'), $params);
    }

    /**
     * Move a disk to another storage of the node, live while the VM runs.
     * With delete, Proxmox removes the old volume once the VM uses the copy.
     */
    public function moveDisk(int $vmid, string $disk, string $storage, ?string $format = null, bool $delete = true): Upid
    {
        return $this->upid($this->client->post($this->path($vmid, 'move_disk'), array_filter([
            'disk' => $disk,
            'storage' => $storage,
            'format' => $format,
            'delete' => $delete ? 1 : null,
        ], fn (mixed $value) => $value !== null)));
    }

    /**
     * Grow a disk to an absolute size (Proxmox cannot shrink disks).
     * Returns a task on Proxmox versions where resizing is asynchronous.
     */
    public function resize(int $vmid, string $disk, int $sizeMib): ?Upid
    {
        $result = $this->client->put($this->path($vmid, 'resize'), ['disk' => $disk, 'size' => "{$sizeMib}M"]);

        return is_string($result) && str_starts_with($result, 'UPID:') ? Upid::parse($result) : null;
    }

    /**
     * A paused VM is `running` with `paused` true (QEMU's status, qmpstatus).
     * `ha_managed`: Proxmox HA manages the VM (`ha.managed`). `pid`: its QEMU
     * process, new after every restart (null while stopped).
     *
     * @return array{status: string, uptime: int|null, paused: bool, ha_managed: bool, pid: int|null}
     *
     * @phpstan-impure
     */
    public function status(int $vmid): array
    {
        $data = $this->client->get($this->path($vmid, 'status/current'));
        $data = is_array($data) ? $data : [];
        $ha = is_array($data['ha'] ?? null) ? $data['ha'] : [];

        return [
            'status' => is_string($data['status'] ?? null) ? $data['status'] : 'unknown',
            'uptime' => is_numeric($data['uptime'] ?? null) ? (int) $data['uptime'] : null,
            'paused' => ($data['qmpstatus'] ?? null) === 'paused',
            'ha_managed' => (int) ($ha['managed'] ?? 0) === 1,
            'pid' => is_numeric($data['pid'] ?? null) ? (int) $data['pid'] : null,
        ];
    }

    /**
     * What the VM is doing right now: CPU, memory, and its network and disk counters (docs/adr/0036).
     */
    public function stats(int $vmid): VmStats
    {
        $data = $this->client->get($this->path($vmid, 'status/current'));

        /** @var array<string, mixed> $data */
        $data = is_array($data) ? $data : [];

        return VmStats::fromArray($data);
    }

    /**
     * Minute averages for the last hour or day, half-hour averages for the last month, oldest first (docs/adr/0036).
     *
     * @return list<RrdPoint>
     */
    public function rrd(int $vmid, bool $day = false, bool $month = false): array
    {
        $points = array_map(
            RrdPoint::fromArray(...),
            ClusterResource::listOfArrays($this->client->get($this->path($vmid, 'rrddata'), ['timeframe' => $month ? 'month' : ($day ? 'day' : 'hour'), 'cf' => 'AVERAGE'])),
        );
        usort($points, fn (RrdPoint $a, RrdPoint $b) => $a->time <=> $b->time);

        return $points;
    }

    /**
     * A shutdown is forced (hard stop) after $timeout seconds (60 by default)
     * unless $forceStop is false; then it waits up to $timeout seconds (120 by
     * default) and fails if the guest is still on. `reboot` waits up to
     * $timeout seconds (120 by default) for the guest to shut down and fails
     * if it does not, the VM left running. `suspend` pauses the VM with
     * its memory kept, `resume` lets a paused VM carry on (docs/adr/0058).
     *
     * @param  'start'|'stop'|'shutdown'|'reboot'|'suspend'|'resume'  $action
     */
    public function power(int $vmid, string $action, bool $forceStop = true, ?int $timeout = null): Upid
    {
        $params = match ($action) {
            'shutdown' => $forceStop ? ['forceStop' => 1, 'timeout' => $timeout ?? 60] : ['timeout' => $timeout ?? 120],
            'reboot' => ['timeout' => $timeout ?? 120],
            default => [],
        };

        return $this->upid($this->client->post($this->path($vmid, "status/{$action}"), $params));
    }

    /**
     * Open a VNC listener for a websocket console (vncwebsocket). Proxmox only
     * waits a few seconds for the connection. With generate-password, the VNC
     * password is separate from the ticket, so the ticket never reaches the browser.
     */
    public function vncProxy(int $vmid): VncProxyTicket
    {
        $data = $this->client->post($this->path($vmid, 'vncproxy'), ['websocket' => 1, 'generate-password' => 1]);

        return VncProxyTicket::fromApi(is_array($data) ? $data : []);
    }

    /**
     * What Proxmox says about moving the VM to $target (docs/adr/0037 §2).
     */
    public function migrationPreconditions(int $vmid, string $target): MigrationPreconditions
    {
        $data = $this->client->get($this->path($vmid, 'migrate'), ['target' => $target]);

        return MigrationPreconditions::fromArray(is_array($data) ? $data : []);
    }

    /**
     * Move the VM to another node of the cluster. A running VM moves live
     * ($online); its local disks are copied to $targetStorage, or to a
     * storage of the same name when null. Disks on shared storage stay.
     */
    public function migrate(int $vmid, string $target, bool $online, ?string $targetStorage = null, bool $withLocalDisks = false, ?int $bwlimitKib = null): Upid
    {
        $params = array_filter([
            'target' => $target,
            'online' => $online ? 1 : null,
            'with-local-disks' => $online && $withLocalDisks ? 1 : null,
            'targetstorage' => $targetStorage,
            'bwlimit' => $bwlimitKib,
        ], fn ($value) => $value !== null);

        return $this->upid($this->client->post($this->path($vmid, 'migrate'), $params));
    }

    /**
     * Move the VM to another cluster (Proxmox: experimental, docs/adr/0037).
     * Every disk is copied to $targetStorage and net0 is put on $targetBridge;
     * with $delete the source VM is removed once the move succeeded, otherwise
     * Proxmox keeps it stopped and locked. A refusal never repeats the token
     * secret of the endpoint.
     *
     * @throws ProxmoxRequestFailed
     */
    public function remoteMigrate(int $vmid, RemoteEndpoint $endpoint, int $targetVmid, string $targetStorage, string $targetBridge, bool $online, bool $delete = true, ?int $bwlimitKib = null): Upid
    {
        $params = array_filter([
            'target-endpoint' => $endpoint->toParameter(),
            'target-vmid' => $targetVmid,
            'target-storage' => $targetStorage,
            'target-bridge' => $targetBridge,
            'online' => $online ? 1 : null,
            'delete' => $delete ? 1 : null,
            'bwlimit' => $bwlimitKib,
        ], fn ($value) => $value !== null);

        try {
            return $this->upid($this->client->post($this->path($vmid, 'remote_migrate'), $params));
        } catch (ProxmoxUnreachable $e) {
            if (! $e->maybeSent) {
                throw $e;
            }

            // Proxmox asks the target for its /cluster/status before it starts the migration and
            // answers, waiting up to 60 s for it, while its API gives up on a request after 30 s
            // (PVE 9.3.1, 2026-12-16): an unreachable target looks like an unreachable source.
            throw ProxmoxUnreachable::noAnswer("Proxmox on {$this->node} did not answer while it contacted the target {$endpoint->host}:{$endpoint->port}; the migration may have started once the target answered");
        } catch (ProxmoxRequestFailed $e) {
            // Proxmox's reason alone ("Connection timed out") does not say which connection.
            throw new ProxmoxRequestFailed("Proxmox on {$this->node} could not start the migration to {$endpoint->host}:{$endpoint->port}: ".$endpoint->mask($e->getMessage()), $e->status);
        }
    }

    /**
     * The VM's snapshots by name with their descriptions and times, without
     * Proxmox's "current" entry (docs/adr/0051).
     *
     * @return array<string, array{description: string, time: int|null}>
     */
    public function snapshots(int $vmid): array
    {
        $data = $this->client->get($this->path($vmid, 'snapshot'));
        $entries = array_filter(ClusterResource::listOfArrays($data), fn (array $snapshot): bool => is_string($snapshot['name'] ?? null));

        // Read as "no snapshots", an unreadable answer would let the panel forget those it has.
        if (! is_array($data) || ! array_is_list($data) || count($entries) !== count($data)) {
            throw new ProxmoxException('Invalid Proxmox snapshot response.');
        }

        $snapshots = [];

        foreach ($entries as $snapshot) {
            $name = $snapshot['name'];

            if ($name !== 'current') {
                $snapshots[$name] = [
                    'description' => is_string($snapshot['description'] ?? null) ? $snapshot['description'] : '',
                    'time' => is_numeric($snapshot['snaptime'] ?? null) ? (int) $snapshot['snaptime'] : null,
                ];
            }
        }

        return $snapshots;
    }

    /**
     * Snapshot the disks and configuration, never the RAM (docs/adr/0051 §3).
     */
    public function snapshot(int $vmid, string $name, string $description): Upid
    {
        return $this->upid($this->client->post($this->path($vmid, 'snapshot'), [
            'snapname' => $name,
            'description' => $description,
            'vmstate' => 0,
        ]));
    }

    /**
     * Take the disks and configuration back to the snapshot; the VM is left as Proxmox leaves it.
     */
    public function rollback(int $vmid, string $name): Upid
    {
        return $this->upid($this->client->post($this->path($vmid, 'snapshot/'.rawurlencode($name).'/rollback')));
    }

    public function deleteSnapshot(int $vmid, string $name): Upid
    {
        return $this->upid($this->client->delete($this->path($vmid, 'snapshot/'.rawurlencode($name))));
    }

    /**
     * Replace the stopped VM with a backup of it (docs/adr/0051 §4): same
     * VMID, its disks and snapshots replaced, the backup's MAC address kept
     * (unique=0). Without a storage, the disks go where they were. A pool
     * only for a VM without configuration, which is created again.
     */
    public function restore(int $vmid, string $archive, ?string $storage, ?string $pool = null, bool $allowIdentityMismatch = false): Upid
    {
        $params = ['vmid' => $vmid, 'archive' => $archive, 'force' => 1, 'unique' => 0];

        if ($allowIdentityMismatch) {
            // Proxmox 9 refuses a backup of another VM identity (a VM cloned again by a reinstall) without it.
            $params['allow-identity-mismatch'] = 1;
        }

        if ($storage !== null) {
            $params['storage'] = $storage;
        }

        if ($pool !== null) {
            $params['pool'] = $pool;
        }

        return $this->upid($this->client->post('/nodes/'.rawurlencode($this->node).'/qemu', $params));
    }

    /**
     * Delete the VM and all of its disks.
     */
    /**
     * Turn a stopped VM into a template. Newer Proxmox versions run it as a
     * task (a UPID); older ones answer when it is done (null).
     */
    public function convertToTemplate(int $vmid): ?Upid
    {
        $result = $this->client->post($this->path($vmid, 'template'));

        return is_string($result) && str_starts_with($result, 'UPID:') ? Upid::parse($result) : null;
    }

    public function destroy(int $vmid): Upid
    {
        return $this->upid($this->client->delete($this->path($vmid), [
            'purge' => 1,
            'destroy-unreferenced-disks' => 1,
        ]));
    }

    /**
     * Turn on the firewall flag of net0 (the VM firewall filters nothing
     * without it), keeping the rest of the interface. Proxmox applies the
     * flag to a running VM at once.
     *
     * @return bool whether net0 had to be changed
     */
    public function enableInterfaceFirewall(int $vmid, int $card = 0): bool
    {
        $net0 = (string) (($this->config($vmid) ?? [])['net'.$card] ?? '');

        if ($net0 === '' || self::interfaceFirewalled($net0)) {
            return false;
        }

        $options = array_values(array_filter(explode(',', $net0), fn (string $option) => ! str_starts_with($option, 'firewall=')));
        $this->updateConfig($vmid, ['net'.$card => implode(',', [...$options, 'firewall=1'])]);

        return true;
    }

    /**
     * Set the bandwidth limit of network cards, keeping the rest of each
     * interface. Proxmox applies it to a running VM at once.
     *
     * @param  list<int>  $cards  indices; cards the VM does not have are skipped
     * @param  string|null  $rate  in MB/s; null for unlimited
     */
    public function setInterfaceRate(int $vmid, array $cards, ?string $rate): void
    {
        $config = $this->config($vmid) ?? [];
        $params = [];

        foreach ($cards as $card) {
            $current = (string) ($config['net'.$card] ?? '');

            if ($current === '') {
                continue;
            }

            $options = array_values(array_filter(explode(',', $current), fn (string $option) => ! str_starts_with($option, 'rate=')));
            $interface = implode(',', $rate === null ? $options : [...$options, 'rate='.$rate]);

            if ($interface !== $current) {
                $params['net'.$card] = $interface;
            }
        }

        if ($params !== []) {
            $this->updateConfig($vmid, $params);
        }
    }

    /**
     * Whether an interface setting like "virtio=…,bridge=vmbr0,firewall=1" has its firewall on.
     */
    public static function interfaceFirewalled(string $interface): bool
    {
        return in_array('firewall=1', explode(',', $interface), true);
    }

    /**
     * Configuration changes that wait for the VM's next start (e.g. cores or
     * memory of a running VM without hotplug): key => new value.
     *
     * @return array<string, mixed>
     */
    public function pendingChanges(int $vmid): array
    {
        $pending = [];

        foreach (ClusterResource::listOfArrays($this->client->get($this->path($vmid, 'pending'))) as $entry) {
            if (is_string($entry['key'] ?? null) && (array_key_exists('pending', $entry) || isset($entry['delete']))) {
                $pending[$entry['key']] = $entry['pending'] ?? null;
            }
        }

        return $pending;
    }

    private function path(int $vmid, string $suffix = ''): string
    {
        return '/nodes/'.rawurlencode($this->node).'/qemu/'.$vmid.($suffix !== '' ? "/{$suffix}" : '');
    }

    private function upid(mixed $result): Upid
    {
        return Upid::parse(is_string($result) ? $result : '');
    }
}

<?php

namespace Tests\Support;

use App\Domain\Apps\AppLogs;
use App\Domain\Servers\GuestScripts;
use App\Domain\Servers\ServerVerifier;
use App\Proxmox\Data\BootDisk;
use App\Proxmox\Resources\GuestAgentResource;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * A tiny in-memory Proxmox for provisioning tests. It understands the endpoints
 * the panel uses for VMs (clone, config, resize, power, delete, firewall),
 * VMID checks and token permissions, and records every write request.
 */
class FakeProxmoxCluster
{
    /** @var array<int, array{node: string, pool: string|null, template: bool, status: string, config: array<string, mixed>, ipset: list<string>|null, ipsets?: array<string, list<string>>, firewall: array<string, mixed>, rules: list<array<string, mixed>>}> ipset: ipfilter-net0, ipsets: the other IP sets by name */
    public array $vms = [];

    /** @var array<string, int> GET /cluster/firewall/options */
    public array $datacenterFirewall = ['enable' => 1];

    /** @var list<array{method: string, path: string, data: array<string, mixed>}> */
    public array $writes = [];

    /** @var array<int, array<string, array{description: string, snaptime: int, config: array<string, mixed>}>> snapshots per VMID by name, with the configuration a rollback brings back (docs/adr/0051) */
    public array $snapshots = [];

    /** When set, taking, rolling back or deleting a snapshot fails with this exit status. */
    public ?string $failSnapshot = null;

    /**
     * Backups per storage, in the order written, with the VM a restore brings back (docs/adr/0051 §4).
     *
     * @var array<string, list<array{volid: string, vmid: int, node: string, size: int, ctime: int, notes: string, vm: array<string, mixed>}>>
     */
    public array $backupVolumes = [];

    /** @var list<array<string, mixed>> vzdump requests */
    public array $vzdumps = [];

    /** @var list<string> volume ids of backups deleted through the storage content */
    public array $deletedBackupVolumes = [];

    /**
     * Like a pool-limited token: Proxmox reaches a backup only through VM.Backup on its VM,
     * so the backups of a VMID with no VM are neither listed nor deletable (PVE 9.3.1).
     */
    public bool $backupsNeedTheirVm = false;

    /** When set, backups, restores and deletes of backups fail with this exit status. */
    public ?string $failBackup = null;

    /** When set, a restore over an existing VM fails as Proxmox 9 refuses a backup of another VM identity, unless allow-identity-mismatch is sent. */
    public bool $restoreIdentityMismatch = false;

    /** @var list<array<string, mixed>> the parameters of every restore */
    public array $restores = [];

    /** @var list<string>|null The log lines of every task; null: Proxmox no longer has it. */
    public ?array $taskLog = null;

    /** @var list<string> UPIDs stopped through DELETE /nodes/{node}/tasks/{upid} */
    public array $stoppedTasks = [];

    /** @var array<int, array{0: array<string, mixed>, 1: self, 2: int}> remote migrations a stop undoes, by source VMID */
    private array $migrationUndo = [];

    /** Whether stopping a remote migration leaves the incoming VM on the target, locked (PVE 9.3.1: its tunnel is gone). */
    public bool $stoppedMigrationLeavesTarget = false;

    /**
     * Requests that time out instead of answering, as a lost connection
     * would: "METHOD path pattern" (a regular expression for the path) to
     * how many of them do. Nothing is done for them.
     *
     * @var array<string, int>
     */
    public array $timeouts = [];

    /**
     * Requests the asked host cannot pass on to the node (pveproxy's 596),
     * keyed like $timeouts. Nothing is done for them.
     *
     * @var array<string, int>
     */
    public array $unforwarded = [];

    /**
     * Requests that Proxmox carries out but answers 596 "Connection timed out"
     * for, as pveproxy does when forwarding to another node takes longer than
     * its 30 s (PVE 9.3.1): "METHOD path pattern" to how many of them do.
     *
     * @var array<string, int>
     */
    public array $proxyTimeouts = [];

    /**
     * Called with the method and path of every request before it is answered.
     *
     * @var (callable(string, string): void)|null
     */
    public $onRequest = null;

    /**
     * Called when a vzdump request arrives, before it answers (to cancel its task meanwhile).
     *
     * @var (callable(): void)|null
     */
    public $onVzdump = null;

    /** @var array<string, list<string>> privileges per ACL path */
    public array $permissions = [];

    /**
     * What GET /cluster/tasks answers: Proxmox lists every task of the cluster to a
     * token with Sys.Audit, also those of guests outside the resource pool.
     *
     * @var list<array<string, mixed>>
     */
    public array $clusterTasks = [];

    /**
     * Privileges per path that Proxmox reports with propagate = 0, like those a
     * VM inherits from its pool. They are granted all the same.
     *
     * @var array<string, list<string>>
     */
    public array $unpropagatedPermissions = [];

    /** When set, clone tasks of this VMID fail with this exit status. */
    public ?string $failClone = null;

    /**
     * Clone tasks that fail this many times more on the target storage's lock, as Proxmox's
     * do when many clones allocate on one storage at once; like Proxmox, they leave no VM.
     */
    public int $storageLockTimeouts = 0;

    /** Clone requests Proxmox answers this many times more without starting a worker. */
    public int $workerStartFailures = 0;

    /** VM deletions that fail this many times more while listing an RBD pool, deleting nothing. */
    public int $destroyListFailures = 0;

    /** How many firewall rules may still be added before the next one is refused (null: no limit). */
    public ?int $ruleAddsBeforeFailure = null;

    /** Disk resizes that fail this many times more on the storage's lock, changing nothing. */
    public int $resizeLockTimeouts = 0;

    /** When set, linked clone requests (full=0) are refused with this message. */
    public ?string $refuseLinkedClone = null;

    /** When set, config changes with tags are refused with this message (limited user tag access). */
    public ?string $refuseTags = null;

    public bool $rejectCloudInitPassword = false;

    /** @var array<int, list<string>> UPIDs reported as running per VMID; they finish once polled */
    public array $activeTasks = [];

    /** @var list<string> UPIDs whose status was requested, in order */
    public array $polledTasks = [];

    /** @var array<string, int> per task type (qmclone, qmdestroy, qmstart…): status checks that still report it running */
    public array $runningPolls = [];

    /** Proxmox answers the list of snapshots without data. */
    public bool $unreadableSnapshots = false;

    /** @var array<string, int> per task type: status checks that still report a stopped task running (it takes a while to end) */
    public array $runningAfterStop = [];

    /**
     * @var array<int, list<array<string, mixed>>> per VMID: what network-get-interfaces answers; by default
     *                                             loopback and eth0 with net0's MAC and the firewall IP set's addresses
     */
    public array $guestInterfaces = [];

    /**
     * @var array<int, list<array<string, mixed>>> per VMID: what get-fsinfo answers; by default an ext4
     *                                             root file system of 10 GiB with 2 GiB used
     */
    public array $guestFileSystems = [];

    /** @var array<int, string> per VMID: what the ServerVerifier script prints; by default every check passes */
    public array $verifyOutput = [];

    /** @var array<int, list<list<string>>> per VMID: commands of the ServerVerifier checks (kept out of guestCommands) */
    public array $verifyCommands = [];

    /**
     * @var array<int, array<string, mixed>> per VMID: changes of a running VM that wait for its next start,
     *                                       like Proxmox without CPU/memory hotplug
     */
    public array $pending = [];

    /** @var array<int, bool> VMIDs whose guest agent does not answer */
    public array $agentDown = [];

    /** @var array<int, list<string>> agent commands (exec, file-read, …) each guest blocks, as RHEL-family qemu-ga does by default */
    public array $agentBlocked = [];

    /** @var array<int, int> per VMID managed by HA: status checks a stop or shutdown takes before the VM is off */
    public array $haStops = [];

    /** @var array<int, int> per VMID managed by HA: status checks a reboot takes before the VM runs again in a new process */
    public array $haReboots = [];

    /** @var array<int, int> per VMID: status checks left of a reboot the HA manager took (counted from haReboots) */
    private array $haRebooting = [];

    /** @var array<int, int> per VMID also in haReboots: status checks it is stopped for before it runs again */
    public array $haRebootDowntime = [];

    /** Whether status/current reports the QEMU process id (null otherwise, as for an unknown pid). */
    public bool $reportsPid = true;

    /** Whether status/current reports uptime from when each VM last started (its `booted_at`) rather than $stats. */
    public bool $tracksUptime = false;

    /** The process id the next started VM gets (status/current's pid). */
    private int $nextPid = 4000;

    /** @var list<int> VMIDs deleted while they were running (Proxmox refuses that) */
    public array $destroyedRunning = [];

    /** @var array<int, array<string, mixed>> per VMID: more fields of status/current (cpu, mem, netin, uptime, …) */
    public array $stats = [];

    /** @var array<int, list<array<string, mixed>>> per VMID: what rrddata answers */
    public array $rrd = [];

    /** @var array<int, bool> VMIDs that /cluster/resources lists with maxdisk 0, as Proxmox can for stopped VMs */
    public array $unknownDiskSize = [];

    /** @var array<int, bool> VMIDs that /cluster/resources lists with maxmem 0, as Proxmox can right after a VM was created */
    public array $unknownMemory = [];

    /** @var array<int, array<string, string>> files inside each guest, by path */
    public array $guestFiles = [];

    /** @var list<array{vmid: int, file: string, bytes: int}> every file-write, in order */
    public array $guestWrites = [];

    /** @var array<int, array<string, string>> passwords set through the agent, by user */
    public array $guestPasswords = [];

    /** @var list<array{vmid: int, command: list<string>, input: string|null}> commands run through the agent */
    public array $guestCommands = [];

    /**
     * Decides what a guest command returns: [exitcode, stdout, stderr]. Defaults to success without output.
     *
     * @var (callable(list<string>, string|null): array{int, string, string})|null
     */
    public $execHandler = null;

    public bool $unsupportedFsInfo = false;

    /**
     * What "cloud-init status" prints per VM, one answer per check; the last repeats ("status: done" by default).
     *
     * @var array<int, list<string>>
     */
    public array $cloudInitStatus = [];

    /** @var array<int, int> how often cloud-init was checked per VM (kept out of guestCommands) */
    public array $cloudInitChecks = [];

    /** How often an app log was read (kept out of guestCommands). */
    public int $guestLogReads = 0;

    /** How many exec-status polls report a command as still running. */
    public int $execPollsUntilExited = 0;

    /**
     * Decides which guest commands keep running until a stop command of
     * GuestScripts ends them (Linux by their PROXMOTION_SCRIPT_RUN marker,
     * Windows by pid); then they report execHandler's output.
     *
     * @var (callable(list<string>): bool)|null
     */
    public $hangs = null;

    /**
     * Called on each exec-status poll of a hanging command, with its pid (to cancel its task meanwhile).
     *
     * @var (callable(int): void)|null
     */
    public $whileHanging = null;

    /** @var array<int, array{exitcode: int, out: string, err: string, polls: int, signal?: int, hanging?: bool, marker?: string|null}> */
    private array $processes = [];

    /** @var list<int> VMs whose guest ignores the reboot request: Proxmox's reboot task times out and the VM keeps running. */
    public array $ignoresReboot = [];

    /** The exit status of the reboot task of the VMs in $ignoresReboot. */
    public string $rebootFailure = 'VM quit/powerdown failed - got timeout';

    /** When set, migrations (migrate, remote_migrate) fail with this exit status and move nothing. */
    public ?string $failMigration = null;

    /** When set, adding a VM to a pool is refused with this message. */
    public ?string $refusePool = null;

    /** @var list<array<string, mixed>> move_disk requests */
    public array $diskMoves = [];

    /**
     * Old volumes a disk move left: a running VM's cloud-init drive is
     * copied, and its old volume stays in use until the VM restarts.
     *
     * @var array<string, list<array{volid: string, vmid: int, in_use: bool}>>
     */
    public array $leftoverVolumes = [];

    /**
     * As for the panel's pool-limited token (PVE 9.3.1): deleting a disk
     * image through the storage needs Datastore.Allocate on it, which the
     * token lacks; the VM's own configuration (delete=unusedN) still frees it.
     */
    public bool $storageDeletesNeedAllocate = false;

    /** @var list<string> move_disk requests refused, by config key */
    public array $refuseDiskMoves = [];

    /** @var list<array<string, mixed>> remote_migrate requests, the endpoint included */
    public array $remoteMigrations = [];

    /** @var array<string, list<array{filename: string, pem: string}>> per node: GET /nodes/{node}/certificates/info */
    public array $certificates = [];

    /** @var array<string, string> per API host: the node that answers there (remote migrations land on it) */
    public array $hostNodes = [];

    /**
     * The token holds VM rights on its resource pool only (docs/adr/0071): asked about a VMID nobody
     * uses, Proxmox then answers 403 instead of "does not exist" (PVE 9.3.1, 2026-12-22).
     */
    public bool $poolOnlyToken = true;

    /** @var list<int> VMIDs that answer "does not exist" on every node but their own, as Proxmox does after a migration */
    public array $strictNode = [];

    /**
     * @var list<string> nodes that are down. As on PVE 9.3.1 (2026-12-16), status/current asked for
     *                   a VM on such a node answers "stopped" from the node that got the request, even
     *                   when HA has started the VM on another node, and /cluster/resources lists the
     *                   VMs still on it as "unknown".
     */
    public array $offlineNodes = [];

    /** @var array<string, self> the clusters by API host, when several are installed (installAll()) */
    private array $network = [];

    /** @var list<string> nodes of the cluster, for /cluster/status and /nodes */
    public array $nodes = ['pve1'];

    /** @var list<string> nodes that left the cluster: every request to them fails */
    public array $departedNodes = [];

    /**
     * Fake several clusters at once, each answering on its own API host:
     * remote migrations go from one to the other (docs/adr/0037).
     *
     * @param  array<string, self>  $clusters  by API host
     */
    public static function installAll(array $clusters): void
    {
        foreach ($clusters as $cluster) {
            $cluster->network = $clusters;
        }

        Http::preventStrayRequests()->fake(function (Request $request) use ($clusters) {
            $host = (string) parse_url($request->url(), PHP_URL_HOST);

            return ($clusters[$host] ?? throw new \RuntimeException("No fake Proxmox answers on {$host}."))->handle($request);
        });
    }

    public function addTemplate(int $vmid, string $node = 'pve1', ?string $pool = 'proxmotion', int $diskMib = 3584): self
    {
        $this->vms[$vmid] = [
            'node' => $node,
            'pool' => $pool,
            'template' => true,
            'status' => 'stopped',
            'config' => [
                'name' => "template-{$vmid}",
                'boot' => 'order=scsi0;ide2;net0',
                'scsi0' => "local-lvm:base-{$vmid}-disk-0,discard=on,size={$diskMib}M",
                'ide2' => 'local-lvm:vm-'.$vmid.'-cloudinit,media=cdrom',
                'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr0',
            ],
            'ipset' => null,
            'ipsets' => [],
            'firewall' => [],
            'rules' => [],
        ];

        return $this;
    }

    public function addVm(int $vmid, string $name, string $node = 'pve1', ?string $pool = 'proxmotion', string $status = 'running'): self
    {
        $this->addTemplate($vmid, $node, $pool);
        $this->vms[$vmid]['template'] = false;
        $this->vms[$vmid]['status'] = $status;
        $this->vms[$vmid]['config']['name'] = $name;

        return $this;
    }

    public function install(): self
    {
        Http::preventStrayRequests()->fake(fn (Request $request) => $this->handle($request));

        return $this;
    }

    /**
     * @return list<string>
     */
    public function writePaths(): array
    {
        return array_map(fn (array $write) => "{$write['method']} {$write['path']}", $this->writes);
    }

    private function handle(Request $request): PromiseInterface
    {
        $method = $request->method();
        $path = (string) preg_replace('#^/api2/json#', '', (string) parse_url($request->url(), PHP_URL_PATH));

        foreach ($this->proxyTimeouts as $key => $count) {
            [$timeoutMethod, $pattern] = explode(' ', $key, 2);

            if ($count > 0 && $timeoutMethod === $method && preg_match($pattern, $path) === 1) {
                $this->proxyTimeouts[$key]--;
                // The node goes on with the request; only its answer is lost.
                $this->answer($request);

                return Create::promiseFor(new Psr7Response(596, ['Content-Type' => 'application/json'], '', '1.1', 'Connection timed out'));
            }
        }

        return $this->answer($request);
    }

    private function answer(Request $request): PromiseInterface
    {
        $method = $request->method();
        $url = parse_url($request->url());
        $path = (string) preg_replace('#^/api2/json#', '', $url['path'] ?? '');
        parse_str($url['query'] ?? '', $query);
        $data = $method === 'GET' || $method === 'DELETE' ? $query : $this->formData($request->body());

        if ($this->onRequest !== null) {
            ($this->onRequest)($method, $path);
        }

        foreach ($this->timeouts as $key => $count) {
            [$timeoutMethod, $pattern] = explode(' ', $key, 2);

            if ($count > 0 && $timeoutMethod === $method && preg_match($pattern, $path) === 1) {
                $this->timeouts[$key]--;

                throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received');
            }
        }

        foreach ($this->unforwarded as $key => $count) {
            [$refusedMethod, $pattern] = explode(' ', $key, 2);

            if ($count > 0 && $refusedMethod === $method && preg_match($pattern, $path) === 1) {
                $this->unforwarded[$key]--;

                return Http::response('', 596);
            }
        }

        if ($method !== 'GET') {
            $this->writes[] = ['method' => $method, 'path' => $path, 'data' => $data];
        }

        return match (true) {
            preg_match('#^/nodes/([^/]+)/#', $path, $m) === 1 && in_array(urldecode($m[1]), $this->departedNodes, true) => Http::response(['data' => null, 'message' => "hostname lookup '{$m[1]}' failed - failed to get address info for: {$m[1]}: Name or service not known\n"], 500),
            $path === '/nodes' => $this->ok(array_map(fn (string $node) => ['type' => 'node', 'node' => $node, 'status' => 'online'], $this->nodes)),
            $path === '/version' => $this->ok(['version' => '9.2.2']),
            $path === '/cluster/nextid' => $this->nextId($query),
            // Proxmox maps each privilege to its propagate flag.
            $path === '/access/permissions' => $this->ok([$query['path'] => [
                ...array_fill_keys($this->permissions[$query['path']] ?? [], 1),
                ...array_fill_keys($this->unpropagatedPermissions[$query['path']] ?? [], 0),
            ]]),
            $path === '/cluster/resources' => $this->ok($this->resources()),
            $path === '/cluster/tasks' => $this->ok($this->clusterTasks),
            $path === '/cluster/firewall/options' => $this->ok($this->datacenterFirewall),
            in_array($path, ['/cluster/ha/status/current', '/cluster/ha/resources'], true) => $this->ok([]),
            $path === '/cluster/status' => $this->ok(array_map(fn (string $node) => ['type' => 'node', 'name' => $node, 'online' => 1], $this->nodes)),
            (bool) preg_match('#^/pools/([^/]+)$#', $path, $m) && $method === 'PUT' => $this->addToPool(urldecode($m[1]), (int) ($data['vms'] ?? 0)),
            (bool) preg_match('#^/pools/([^/]+)$#', $path, $m) && $method === 'GET' => $this->ok(['members' => array_values(array_map(fn (int $vmid) => ['vmid' => $vmid, 'type' => 'qemu'], array_keys(array_filter($this->vms, fn (array $vm) => ($vm['pool'] ?? null) === urldecode($m[1])))))]),
            (bool) preg_match('#^/nodes/([^/]+)/tasks$#', $path) => $this->ok(array_map(
                fn (string $upid) => ['upid' => $upid],
                $this->activeTasks[(int) ($query['vmid'] ?? 0)] ?? [],
            )),
            (bool) preg_match('#^/nodes/([^/]+)/tasks/(.+)/status$#', $path, $m) => $this->taskStatus(urldecode($m[2])),
            (bool) preg_match('#^/nodes/([^/]+)/tasks/(.+)/log$#', $path) => $this->taskLog === null
                ? Http::response(['data' => null, 'message' => 'no such task'], 500)
                : $this->ok(array_map(fn (string $line, int $n): array => ['n' => $n + 1, 't' => $line], $this->taskLog, array_keys($this->taskLog))),
            (bool) preg_match('#^/nodes/([^/]+)/tasks/([^/]+)$#', $path, $m) && $method === 'DELETE' => $this->stopTask(urldecode($m[2])),
            // Backups (docs/adr/0051 §4).
            (bool) preg_match('#^/nodes/([^/]+)/certificates/info$#', $path, $m) => $this->ok($this->certificates[urldecode($m[1])] ?? []),
            (bool) preg_match('#^/nodes/([^/]+)/vzdump$#', $path, $m) && $method === 'POST' => $this->vzdump($m[1], $data),
            (bool) preg_match('#^/nodes/([^/]+)/storage/([^/]+)/content$#', $path, $m) && $method === 'GET' => $this->backupList(urldecode($m[2]), $query),
            (bool) preg_match('#^/nodes/([^/]+)/storage/([^/]+)/content/(.+)$#', $path, $m) && $method === 'DELETE' => $this->deleteBackupVolume($m[1], urldecode($m[2]), urldecode($m[3])),
            (bool) preg_match('#^/nodes/([^/]+)/lxc$#', $path, $m) && $method === 'POST' => $this->createContainer($m[1], $data),
            (bool) preg_match('#^/nodes/([^/]+)/qemu$#', $path, $m) && $method === 'POST' => $this->restoreBackup($m[1], $data),
            (bool) preg_match('#^/nodes/([^/]+)/(?:qemu|lxc)/(\d+)(.*)$#', $path, $m) => $this->qemu($method, $m[1], (int) $m[2], $m[3], $data),
            default => Http::response(['data' => null], 501),
        };
    }

    /** @param array<string, mixed> $data */
    private function createContainer(string $node, array $data): PromiseInterface
    {
        $vmid = (int) $data['vmid'];
        foreach ($data as $key => &$value) {
            if (preg_match('/^net[0-9]+$/', $key) === 1 && is_string($value) && ! str_contains($value, 'hwaddr=')) {
                $value .= ',hwaddr=BC:24:11:'.sprintf('%02X:%02X:%02X', $vmid % 256, random_int(0, 255), random_int(0, 255));
            }
        }
        unset($value);
        $this->vms[$vmid] = ['node' => $node, 'pool' => isset($data['pool']) ? (string) $data['pool'] : null, 'template' => false, 'status' => 'stopped', 'config' => $data, 'ipset' => null, 'firewall' => [], 'rules' => []];

        return $this->upid($node, 'vzcreate', $vmid);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function nextId(array $query): PromiseInterface
    {
        if (isset($query['vmid'])) {
            return isset($this->vms[(int) $query['vmid']])
                ? Http::response(['data' => null, 'errors' => ['vmid' => 'VM already exists']], 400)
                : $this->ok((string) $query['vmid']);
        }

        $id = 100;

        while (isset($this->vms[$id])) {
            $id++;
        }

        return $this->ok((string) $id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function qemu(string $method, string $node, int $vmid, string $suffix, array $data): PromiseInterface
    {
        $vm = $this->vms[$vmid] ?? null;

        if ($vm !== null && in_array($vmid, $this->strictNode, true) && $vm['node'] !== $node) {
            $vm = null;
        }

        if ($vm !== null && $suffix === '/status/current' && in_array($node, $this->offlineNodes, true)) {
            return $this->ok(['vmid' => $vmid, 'status' => 'stopped', 'qmpstatus' => 'stopped', 'uptime' => 0]);
        }

        if ($suffix === '/clone' && $method === 'POST') {
            if ($this->workerStartFailures > 0) {
                $this->workerStartFailures--;

                return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', 'got no worker upid - start worker failed'));
            }

            $newId = (int) $data['newid'];
            $linked = (string) ($data['full'] ?? '1') === '0';

            if ($linked && isset($data['storage'])) {
                return Create::promiseFor(new Psr7Response(400, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "Parameter verification failed. storage: parameter 'storage' not allowed for linked clones"));
            }

            if ($linked && $this->refuseLinkedClone !== null) {
                return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', $this->refuseLinkedClone));
            }

            if ($this->storageLockTimeouts > 0) {
                $this->storageLockTimeouts--;

                return $this->upid($node, 'qmclonelock-fail', $vmid);
            }

            $this->vms[$newId] = [
                ...$this->vms[$vmid],
                'node' => (string) ($data['target'] ?? $node),
                'pool' => isset($data['pool']) ? (string) $data['pool'] : null,
                'template' => false,
                'status' => 'stopped',
            ];
            $this->vms[$newId]['config']['name'] = $data['name'];

            if (isset($data['description'])) {
                $this->vms[$newId]['config']['description'] = (string) $data['description'];
            }
            // A linked clone's volume names its base volume, as on thin LVM and ZFS.
            $this->vms[$newId]['config']['scsi0'] = $linked
                ? (string) preg_replace('/^([^:]+):(base-\d+-disk-\d+)/', "\$1:\$2/vm-{$newId}-disk-0", (string) $this->vms[$vmid]['config']['scsi0'])
                : str_replace("base-{$vmid}", "vm-{$newId}", (string) $this->vms[$vmid]['config']['scsi0']);
            // Proxmox names the clone's cloud-init drive after the new VM.
            if (isset($this->vms[$vmid]['config']['ide2'])) {
                $this->vms[$newId]['config']['ide2'] = str_replace("vm-{$vmid}-", "vm-{$newId}-", (string) $this->vms[$vmid]['config']['ide2']);
            }

            // Proxmox runs a clone as a task of the source VM.
            return $this->upid($node, $this->failClone !== null ? 'qmclone-fail' : 'qmclone', $vmid);
        }

        if ($vm === null) {
            if ($this->poolOnlyToken && ! isset($this->vms[$vmid])) {
                return Create::promiseFor(new Psr7Response(403, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "Permission check failed (/vms/{$vmid}, VM.Audit)"));
            }

            // Proxmox puts this message in the HTTP status line.
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "Configuration file 'nodes/{$node}/qemu-server/{$vmid}.conf' does not exist"));
        }

        return match (true) {
            // Like Proxmox VE 9.3.1: every other node allowed, and listed again without reasons in not_allowed_nodes.
            $suffix === '/migrate' && $method === 'GET' => $this->ok([
                'running' => $vm['status'] === 'running' ? 1 : 0,
                'allowed_nodes' => array_values(array_diff($this->nodes, [$node])),
                'not_allowed_nodes' => array_fill_keys(array_values(array_diff($this->nodes, [$node])), []),
                'local_resources' => [],
                'local_disks' => [],
            ]),
            $suffix === '/migrate' && $method === 'POST' => $this->migrate($node, $vmid, $data),
            // Converting a VM into a template: its disks become base volumes (PVE answers a task).
            $suffix === '/template' && $method === 'POST' => $this->convertToTemplate($node, $vmid),
            $suffix === '/move_disk' && $method === 'POST' => $this->moveDisk($node, $vmid, $data),
            $suffix === '/remote_migrate' && $method === 'POST' => $this->remoteMigrate($node, $vmid, $data),
            $suffix === '' && $method === 'DELETE' => $this->destroyVm($node, $vmid),
            $suffix === '/snapshot' && $method === 'GET' => $this->snapshotList($vmid),
            $suffix === '/snapshot' && $method === 'POST' => $this->takeSnapshot($node, $vmid, $data),
            (bool) preg_match('#^/snapshot/([A-Za-z0-9_-]+)/rollback$#', $suffix, $m) && $method === 'POST' => $this->rollbackSnapshot($node, $vmid, $m[1]),
            (bool) preg_match('#^/snapshot/([A-Za-z0-9_-]+)$#', $suffix, $m) && $method === 'DELETE' => $this->deleteSnapshot($node, $vmid, $m[1]),
            $suffix === '/config' && $method === 'GET' => $this->ok($vm['config']),
            $suffix === '/config' && $method === 'PUT' => $this->updateConfig($vmid, $data),
            $suffix === '/pending' && $method === 'GET' => $this->pendingOf($vmid),
            $suffix === '/resize' && $method === 'PUT' => $this->resize($vmid, $data),
            $suffix === '/status/current' => $this->haStopCheck($vmid) ?? $this->haRebootCheck($vmid) ?? $this->ok([
                ...($this->stats[$vmid] ?? []),
                'status' => $this->vms[$vmid]['status'],
                'pid' => $this->reportsPid ? ($this->vms[$vmid]['pid'] ?? null) : null,
                ...($this->tracksUptime ? ['uptime' => $this->vms[$vmid]['status'] === 'running' ? Carbon::now()->getTimestamp() - (int) ($this->vms[$vmid]['booted_at'] ?? Carbon::now()->getTimestamp()) : 0] : []),
                'qmpstatus' => ($vm['paused'] ?? false) ? 'paused' : $vm['status'],
            ]),
            $suffix === '/rrddata' => $this->ok($this->rrd[$vmid] ?? []),
            (bool) preg_match('#^/status/(start|stop|shutdown|reboot|suspend|resume)$#', $suffix, $m) => $this->power($node, $vmid, $m[1]),
            $suffix === '/vncproxy' && $method === 'POST' => $this->vncProxy($node, $vmid),
            str_starts_with($suffix, '/agent/') => $this->agent($vmid, substr($suffix, 7), $data),
            $suffix === '/firewall/options' && $method === 'GET' => $this->ok($vm['firewall']),
            $suffix === '/firewall/options' => $this->firewallOptions($vmid, $data),
            $suffix === '/firewall/rules' && $method === 'GET' => $this->ok(array_map(fn (array $rule, int $pos) => [...$rule, 'pos' => $pos], $vm['rules'], array_keys($vm['rules']))),
            $suffix === '/firewall/rules' => $this->addRule($vmid, $data),
            (bool) preg_match('#^/firewall/rules/(\d+)$#', $suffix, $m) && $method === 'DELETE' => $this->deleteRule($vmid, (int) $m[1]),
            $suffix === '/firewall/aliases' && $method === 'GET' => $this->ok(array_map(fn (string $name) => ['name' => $name], array_keys($vm['aliases'] ?? []))),
            (bool) preg_match('#^/firewall/aliases/([^/]+)$#', $suffix, $m) && $method === 'DELETE' => $this->deleteAlias($vmid, rawurldecode($m[1])),
            $suffix === '/firewall/ipset' && $method === 'GET' => $this->ok($this->ipsetNames($vm)),
            $suffix === '/firewall/ipset' => $this->createIpset($vmid, (string) ($data['name'] ?? 'ipfilter-net0')),
            (bool) preg_match('#^/firewall/ipset/([A-Za-z0-9_-]+)$#', $suffix, $m) && $method === 'GET' => $this->ok(array_map(fn ($cidr) => ['cidr' => $cidr], $this->ipsetEntries($vm, $m[1]))),
            (bool) preg_match('#^/firewall/ipset/([A-Za-z0-9_-]+)$#', $suffix, $m) && $method === 'DELETE' => $this->deleteIpset($vmid, $m[1]),
            (bool) preg_match('#^/firewall/ipset/([A-Za-z0-9_-]+)$#', $suffix, $m) => $this->addToIpset($vmid, (string) $data['cidr'], $m[1]),
            (bool) preg_match('#^/firewall/ipset/([A-Za-z0-9_-]+)/(.+)$#', $suffix, $m) && $method === 'DELETE' => $this->removeFromIpset($vmid, rawurldecode($m[2]), $m[1]),
            default => Http::response(['data' => null], 501),
        };
    }

    /**
     * Parse a form body like Proxmox does: a repeated key becomes a list.
     *
     * @return array<string, mixed>
     */
    private function formData(string $body): array
    {
        $data = [];

        foreach ($body === '' ? [] : explode('&', $body) as $pair) {
            [$key, $value] = array_map('rawurldecode', array_pad(explode('=', str_replace('+', ' ', $pair), 2), 2, ''));

            if (! array_key_exists($key, $data)) {
                $data[$key] = $value;
            } else {
                $data[$key] = [...(array) $data[$key], $value];
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function agent(int $vmid, string $command, array $data): PromiseInterface
    {
        if ($this->vms[$vmid]['status'] !== 'running' || ($this->agentDown[$vmid] ?? false)) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', 'QEMU guest agent is not running'));
        }

        if (in_array($command, $this->agentBlocked[$vmid] ?? [], true)) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "Agent error: Command guest-{$command} has been disabled: the command is not allowed"));
        }

        switch ($command) {
            case 'ping':
                return $this->ok(['result' => []]);
            case 'file-write':
                $content = (string) $data['content'];
                $this->guestFiles[$vmid][(string) $data['file']] = ($data['encode'] ?? '1') === '0' ? (string) base64_decode($content, true) : $content;
                $this->guestWrites[] = ['vmid' => $vmid, 'file' => (string) $data['file'], 'bytes' => strlen($this->guestFiles[$vmid][(string) $data['file']])];

                return $this->ok(null);
            case 'file-read':
                $file = (string) $data['file'];

                if (! isset($this->guestFiles[$vmid][$file])) {
                    return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', 'guest-file-open failed: No such file or directory'));
                }

                // Like Proxmox: one character per byte of the file.
                return $this->ok(['content' => mb_convert_encoding($this->guestFiles[$vmid][$file], 'UTF-8', 'ISO-8859-1')]);
            case 'exec':
                $commandLine = array_values((array) $data['command']);
                $input = isset($data['input-data']) ? (string) $data['input-data'] : null;

                // Reading an app log (AppGuest::readCommand(), Linux and Windows): a byte range of a guest file, base64-encoded.
                $internal = false;
                $read = match (true) {
                    ($commandLine[2] ?? null) === AppLogs::READ_SCRIPT => 4,
                    str_ends_with($commandLine[6] ?? '', '/read-log.ps1') => 7,
                    default => null,
                };

                if (($commandLine[3] ?? null) === ServerVerifier::SCRIPT_NAME || str_contains($commandLine[4] ?? '', 'Resolve-DnsName')) {
                    // The checks after a create or reinstall (kept out of guestCommands).
                    $this->verifyCommands[$vmid][] = $commandLine;
                    [$exitCode, $out, $err] = [0, $this->verifyOutput[$vmid] ?? $this->passingChecks($vmid, $commandLine), ''];
                } elseif ($commandLine === GuestScripts::CLOUD_INIT_STATUS_COMMAND) {
                    // The cloud-init check of a new Linux system (kept out of guestCommands).
                    $answers = $this->cloudInitStatus[$vmid] ?? ['status: done'];
                    [$exitCode, $out, $err] = [0, $answers[min($this->cloudInitChecks[$vmid] ?? 0, count($answers) - 1)]."\n", ''];
                    $this->cloudInitChecks[$vmid] = ($this->cloudInitChecks[$vmid] ?? 0) + 1;
                } elseif ($commandLine[0] === 'sh' && in_array($commandLine[2] ?? null, [GuestScripts::LINUX_STAGE_SCRIPT, GuestScripts::LINUX_INSTALL_SCRIPT, GuestAgentResource::APPEND_SCRIPT], true)) {
                    // Staging and moving guest script files, appending the pieces of a write (kept out of guestCommands).
                    [$exitCode, $out, $err] = [$this->moveGuestFiles($vmid, $commandLine) ? 0 : 1, '', ''];
                    $internal = true;
                } elseif (array_slice($commandLine, 0, 5) === ['cmd.exe', '/c', 'del', '/f', '/q']) {
                    // Deleting guest script files before they are written again (kept out of guestCommands).
                    foreach (array_slice($commandLine, 5) as $path) {
                        unset($this->guestFiles[$vmid][$path]);
                    }
                    [$exitCode, $out, $err] = [0, '', ''];
                    $internal = true;
                } elseif ($read !== null) {
                    $this->guestLogReads++;
                    $file = $this->guestFiles[$vmid][$commandLine[$read]] ?? null;
                    [$exitCode, $out, $err] = $file === null
                        ? [1, '', 'No such file or directory']
                        : [0, base64_encode(substr($file, (int) $commandLine[$read + 1], (int) $commandLine[$read + 2])), ''];
                } else {
                    $this->guestCommands[] = ['vmid' => $vmid, 'command' => $commandLine, 'input' => $input];
                    [$exitCode, $out, $err] = $this->stopHanging($commandLine)
                        ? [0, '', '']
                        : ($this->execHandler !== null ? ($this->execHandler)($commandLine, $input) : [0, '', '']);
                }
                $pid = 1000 + count($this->processes);
                $this->processes[$pid] = ['exitcode' => $exitCode, 'out' => $out, 'err' => $err, 'polls' => 0];

                if ($read === null && ! $internal && $this->hangs !== null && ($this->hangs)($commandLine)) {
                    $marker = $commandLine[0] === 'env' && str_starts_with($commandLine[1] ?? '', 'PROXMOTION_SCRIPT_RUN=') ? substr($commandLine[1], 22) : null;
                    $this->processes[$pid] += ['hanging' => true, 'marker' => $marker];
                }

                return $this->ok(['pid' => $pid]);
            case 'exec-status':
                $pid = (int) $data['pid'];
                $process = &$this->processes[$pid];

                if (($process['hanging'] ?? false) === true) {
                    if ($this->whileHanging !== null) {
                        ($this->whileHanging)($pid);
                    }

                    return $this->ok(['exited' => 0]);
                }

                if ($this->execPollsUntilExited > $process['polls']++) {
                    return $this->ok(['exited' => 0]);
                }

                return $this->ok(array_filter([
                    'exited' => 1,
                    'exitcode' => isset($process['signal']) ? null : $process['exitcode'],
                    'signal' => $process['signal'] ?? null,
                    'out-data' => $process['out'],
                    'err-data' => $process['err'],
                ], fn ($value) => $value !== '' && $value !== null));
            case 'network-get-interfaces':
                return $this->ok(['result' => $this->guestInterfaces[$vmid] ?? $this->defaultInterfaces($vmid)]);
            case 'get-host-name':
                return $this->ok(['result' => ['host-name' => (string) ($this->vms[$vmid]['config']['name'] ?? 'localhost')]]);
            case 'get-osinfo':
                return $this->ok(['result' => ['id' => 'debian', 'pretty-name' => 'Debian GNU/Linux 13 (trixie)', 'version-id' => '13']]);
            case 'get-fsinfo':
                if ($this->unsupportedFsInfo) {
                    return $this->ok(['result' => ['error' => ['class' => 'CommandNotFound']]]);
                }

                return $this->ok(['result' => $this->guestFileSystems[$vmid] ?? [
                    ['name' => 'sda1', 'mountpoint' => '/', 'type' => 'ext4', 'used-bytes' => 2 * 1024 ** 3, 'total-bytes' => 10 * 1024 ** 3, 'disk' => []],
                ]]);
            case 'set-user-password':
                $this->guestPasswords[$vmid][(string) $data['username']] = (string) $data['password'];

                return $this->ok(['result' => []]);
            default:
                return Http::response(['data' => null], 501);
        }
    }

    /**
     * What the staging, install and append commands do to the guest's files.
     *
     * @param  list<string>  $command
     */
    private function moveGuestFiles(int $vmid, array $command): bool
    {
        $files = &$this->guestFiles[$vmid];
        $files ??= [];

        if ($command[2] === GuestAgentResource::APPEND_SCRIPT) {
            if (! isset($files[$command[4].'.part'], $files[$command[4]])) {
                return false;
            }

            $files[$command[4]] .= $files[$command[4].'.part'];
            unset($files[$command[4].'.part']);

            return true;
        }

        $stage = $command[4].'/.incoming/';

        if ($command[2] === GuestScripts::LINUX_STAGE_SCRIPT) {
            $files = array_filter($files, fn (string $path) => ! str_starts_with($path, $stage), ARRAY_FILTER_USE_KEY);

            return true;
        }

        $moves = [$command[5].'.json' => $command[4].'/'.$command[5].'.json', $command[5].'.vars' => $command[4].'/'.$command[5].'.vars', 'script' => $command[6]];

        foreach ($moves as $from => $to) {
            if (! isset($files[$stage.$from])) {
                return false;
            }

            $files[$to] = $files[$stage.$from];
            unset($files[$stage.$from]);
        }

        return true;
    }

    /**
     * A stop command of GuestScripts ends the hanging commands it finds:
     * Linux and FreeBSD ones by their marker (killed, signal 9), Windows ones by pid
     * (exit code 1, as Stop-Process -Force leaves it).
     *
     * @param  list<string>  $command
     */
    private function stopHanging(array $command): bool
    {
        if ($command[0] === 'sh' && in_array($command[2] ?? null, [GuestScripts::LINUX_STOP_SCRIPT, GuestScripts::FREEBSD_STOP_SCRIPT], true)) {
            $matches = fn (int $pid, array $process) => ($process['marker'] ?? null) === $command[4];
            $ending = ['signal' => 9];
        } elseif ($command[0] === 'powershell.exe' && preg_match('/\$tree\.Add\((\d+)\)/', $command[4] ?? '', $found) === 1) {
            $matches = fn (int $pid) => $pid === (int) $found[1];
            $ending = ['exitcode' => 1];
        } else {
            return false;
        }

        foreach ($this->processes as $pid => $process) {
            if (($process['hanging'] ?? false) === true && $matches($pid, $process)) {
                $this->processes[$pid] = ['hanging' => false] + $ending + $process;
            }
        }

        return true;
    }

    /**
     * Loopback and eth0 with net0's MAC address and every address of the firewall IP set.
     *
     * @return list<array<string, mixed>>
     */
    private function defaultInterfaces(int $vmid): array
    {
        $interfaces = [['name' => 'lo', 'hardware-address' => '00:00:00:00:00:00', 'ip-addresses' => [['ip-address' => '127.0.0.1', 'ip-address-type' => 'ipv4']]]];
        foreach ($this->vms[$vmid]['config'] as $key => $value) {
            if (preg_match('/^net([0-9]+)$/', $key, $number) !== 1 || ! is_string($value)) {
                continue;
            }
            $mac = preg_match('/=([0-9A-F]{2}(:[0-9A-F]{2}){5})/i', $value, $match) === 1 ? strtolower($match[1]) : '';
            $entries = $key === 'net0' ? ($this->vms[$vmid]['ipset'] ?? []) : ($this->vms[$vmid]['ipsets']['ipfilter-'.$key] ?? []);
            $interfaces[] = ['name' => 'eth'.$number[1], 'hardware-address' => $mac, 'ip-addresses' => array_map(fn (string $cidr) => [
                'ip-address' => explode('/', $cidr)[0],
                'ip-address-type' => str_contains($cidr, ':') ? 'ipv6' : 'ipv4',
            ], $entries)];
        }

        return $interfaces;
    }

    /**
     * What the ServerVerifier script prints when everything is as the panel
     * set it up: the VM name as hostname, the boot disk's size, every gateway
     * answering and DNS resolving.
     *
     * @param  list<string>  $command
     */
    private function passingChecks(int $vmid, array $command): string
    {
        $config = $this->vms[$vmid]['config'];
        $disk = BootDisk::fromConfig($config);
        $gateways = ($command[3] ?? null) === ServerVerifier::SCRIPT_NAME
            ? array_filter([$command[4] ?? '-', $command[5] ?? '-'], fn (string $gateway) => $gateway !== '-')
            : (preg_match_all("/'([0-9a-f.:]+)'/i", explode('$name', $command[4] ?? '')[0], $matches) > 0 ? $matches[1] : []);

        $lines = ['hostname='.($config['name'] ?? ''), 'disk='.($disk === null ? '' : $disk->sizeMib * 1024 * 1024)];

        foreach ($gateways as $gateway) {
            $lines[] = "gateway={$gateway} ok";
        }

        $lines[] = 'dns=ok';

        return implode("\n", $lines)."\n";
    }

    private function vncProxy(string $node, int $vmid): PromiseInterface
    {
        if ($this->vms[$vmid]['status'] !== 'running') {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "VM {$vmid} not running"));
        }

        return $this->ok([
            'port' => '5900',
            'ticket' => "PVEVNC:{$vmid}:fake-ticket",
            'password' => 'fake-vnc-password',
            'cert' => '-----BEGIN CERTIFICATE-----',
            'user' => 'proxmotion@pve!panel',
            'upid' => "UPID:{$node}:00001234:00005678:65000000:vncproxy:{$vmid}:proxmotion@pve!panel:",
        ]);
    }

    private function upid(string $node, string $type, int $vmid): PromiseInterface
    {
        return $this->ok("UPID:{$node}:00001234:00ABCDEF:6512ABCD:{$type}:{$vmid}:proxmotion@pve!panel:");
    }

    private function taskStatus(string $upid): PromiseInterface
    {
        $failed = str_contains($upid, '-fail:');
        $this->polledTasks[] = $upid;
        $type = explode(':', $upid)[5] ?? '';

        // A stopped task ends at once, as Proxmox reports a task it killed.
        if (in_array($upid, $this->stoppedTasks, true) && ($this->runningAfterStop[$type] ?? 0) > 0) {
            $this->runningAfterStop[$type]--;

            return $this->ok(['status' => 'running']);
        }

        if (in_array($upid, $this->stoppedTasks, true)) {
            return $this->ok(['status' => 'stopped', 'exitstatus' => 'interrupted by signal']);
        }

        if (($this->runningPolls[$type] ?? 0) > 0) {
            $this->runningPolls[$type]--;

            return $this->ok(['status' => 'running']);
        }

        foreach ($this->activeTasks as $vmid => $upids) {
            $this->activeTasks[$vmid] = array_values(array_diff($upids, [$upid]));
        }

        $failure = match (true) {
            str_contains($upid, ':qmigrate-fail:') => $this->failMigration,
            (bool) preg_match('/:qm(snapshot|rollback|delsnapshot)-fail:/', $upid) => $this->failSnapshot,
            str_contains($upid, ':qmreboot-fail:') => $this->rebootFailure,
            str_contains($upid, ':resizelock-fail:') => "can't lock file '/var/lock/pve-manager/pve-storage-local-lvm' - got timeout",
            str_contains($upid, ':qmdestroyrbd-fail:') => 'rbd error: rbd: listing images failed: (2) No such file or directory',
            str_contains($upid, ':qmclonelock-fail:') => "clone failed: can't lock file '/var/lock/pve-manager/pve-storage-local-lvm' - got timeout",
            str_contains($upid, ':qmrestoreid-fail:') => "backup belongs to another guest: its uid 'aaaa' differs from uid 'bbbb' of the existing VM - use 'allow-identity-mismatch' to overwrite the VM anyway",
            str_contains($upid, ':imgdelinuse-fail:') => "lvremove 'pve/vm-cloudinit' error:   Logical volume in use.",
            (bool) preg_match('/:(vzdump|qmrestore|imgdel)-fail:/', $upid) => $this->failBackup,
            default => $this->failClone,
        };

        return $this->ok(['status' => 'stopped', 'exitstatus' => $failed ? (string) $failure : 'OK']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updateConfig(int $vmid, array $data): PromiseInterface
    {
        if ($this->rejectCloudInitPassword && isset($data['cipassword'])) {
            return Create::promiseFor(new Psr7Response(400, ['Content-Type' => 'application/json'], json_encode([
                'errors' => ['cipassword' => 'Rejected '.$data['cipassword']],
            ], JSON_THROW_ON_ERROR)));
        }

        if ($this->refuseTags !== null && array_key_exists('tags', $data)) {
            return Create::promiseFor(new Psr7Response(403, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', $this->refuseTags));
        }

        foreach (array_filter(explode(',', (string) ($data['delete'] ?? ''))) as $key) {
            // Deleting an unused disk frees its volume, unless the running VM still has it open.
            if (str_starts_with($key, 'unused') && is_string($volid = $this->vms[$vmid]['config'][$key] ?? null)) {
                $storage = (string) strstr($volid, ':', true);
                foreach ($this->leftoverVolumes[$storage] ?? [] as $i => $volume) {
                    if ($volume['volid'] === $volid && $volume['in_use']) {
                        return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "lvremove '{$volid}' error: Logical volume in use."));
                    }
                    if ($volume['volid'] === $volid) {
                        unset($this->leftoverVolumes[$storage][$i]);
                        $this->leftoverVolumes[$storage] = array_values($this->leftoverVolumes[$storage]);
                    }
                }
            }

            unset($this->vms[$vmid]['config'][$key]);
        }

        unset($data['delete']);

        foreach ($data as $key => $value) {
            // Without hotplug, Proxmox keeps CPU and memory changes of a running VM for its next start.
            if ($this->vms[$vmid]['status'] === 'running' && in_array($key, ['cores', 'sockets', 'memory'], true) && (string) ($this->vms[$vmid]['config'][$key] ?? '') !== (string) $value) {
                $this->pending[$vmid][$key] = $value;

                continue;
            }

            $this->vms[$vmid]['config'][$key] = $value;
        }

        // Proxmox generates a MAC when none is given.
        foreach ($this->vms[$vmid]['config'] as $key => $net) {
            if (preg_match('/^net[0-9]+$/', $key) === 1 && is_string($net) && $net !== '' && ! preg_match('/^\w+=[0-9A-F:]{17}/i', $net)) {
                $this->vms[$vmid]['config'][$key] = preg_replace('/^(\w+)/', '$1=BC:24:11:'.sprintf('%02X:%02X:%02X', $vmid % 256, random_int(0, 255), random_int(0, 255)), $net, 1);
            }
        }

        return $this->ok(null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resize(int $vmid, array $data): PromiseInterface
    {
        $disk = (string) $data['disk'];

        if ($this->resizeLockTimeouts > 0) {
            $this->resizeLockTimeouts--;

            return $this->upid((string) $this->vms[$vmid]['node'], 'resizelock-fail', $vmid);
        }

        $this->vms[$vmid]['config'][$disk] = preg_replace('/size=[^,]+/', 'size='.$data['size'], (string) $this->vms[$vmid]['config'][$disk]);

        return $this->ok(null);
    }

    /**
     * Counts down an HA stop on each status check (null: answer as usual).
     */
    private function haStopCheck(int $vmid): ?PromiseInterface
    {
        if (isset($this->haStops[$vmid]) && ($this->vms[$vmid]['status'] ?? null) === 'running' && --$this->haStops[$vmid] <= 0) {
            $this->vms[$vmid]['status'] = 'stopped';
            $this->vms[$vmid]['pid'] = null;
            unset($this->haStops[$vmid]);
        }

        return null;
    }

    private function haRebootCheck(int $vmid): ?PromiseInterface
    {
        if (isset($this->haRebooting[$vmid]) && --$this->haRebooting[$vmid] <= 0) {
            // The HA manager stops the VM, then starts it again.
            if (($this->haRebootDowntime[$vmid] ?? 0) > 0) {
                $this->haRebootDowntime[$vmid]--;
                $this->vms[$vmid]['status'] = 'stopped';
                $this->vms[$vmid]['pid'] = null;

                return null;
            }

            unset($this->haRebooting[$vmid], $this->haRebootDowntime[$vmid]);
            $this->restart($vmid);
        }

        return null;
    }

    /**
     * The VM runs again in a new QEMU process, with the changes Proxmox kept pending.
     */
    private function restart(int $vmid): void
    {
        foreach ($this->pending[$vmid] ?? [] as $key => $value) {
            $this->vms[$vmid]['config'][$key] = $value;
        }

        unset($this->pending[$vmid]);
        $this->vms[$vmid]['status'] = 'running';
        $this->vms[$vmid]['paused'] = false;
        $this->vms[$vmid]['pid'] = $this->nextPid++;
        $this->vms[$vmid]['booted_at'] = Carbon::now()->getTimestamp();
    }

    private function power(string $node, int $vmid, string $action): PromiseInterface
    {
        // Proxmox HA only takes the request: the VM restarts after some status checks.
        if ($action === 'reboot' && isset($this->haReboots[$vmid])) {
            // Counted from the request on.
            $this->haRebooting[$vmid] = $this->haReboots[$vmid];

            return $this->upid($node, 'hareboot', $vmid);
        }

        if ($action === 'reboot' && in_array($vmid, $this->ignoresReboot, true)) {
            return $this->upid($node, 'qmreboot-fail', $vmid);
        }

        // A QEMU process that ends (or a new one) lets go of old volumes.
        if (in_array($action, ['start', 'reboot', 'stop', 'shutdown'], true)) {
            foreach ($this->leftoverVolumes as $storage => $volumes) {
                foreach ($volumes as $i => $volume) {
                    if ($volume['vmid'] === $vmid) {
                        $this->leftoverVolumes[$storage][$i]['in_use'] = false;
                    }
                }
            }
        }

        if (in_array($action, ['start', 'reboot'], true)) {
            // A (re)start applies pending changes.
            foreach ($this->pending[$vmid] ?? [] as $key => $value) {
                $this->vms[$vmid]['config'][$key] = $value;
            }

            unset($this->pending[$vmid]);
        }

        // A paused VM stays running with its memory (docs/adr/0058).
        if (in_array($action, ['suspend', 'resume'], true)) {
            $this->vms[$vmid]['paused'] = $action === 'suspend';

            return $this->upid($node, $action === 'suspend' ? 'qmpause' : 'qmresume', $vmid);
        }

        // Proxmox HA only takes the request: the VM stops after some status checks (PVE 9.3.1).
        if (in_array($action, ['stop', 'shutdown'], true) && isset($this->haStops[$vmid])) {
            return $this->upid($node, "ha{$action}", $vmid);
        }

        $this->vms[$vmid]['status'] = in_array($action, ['start', 'reboot'], true) ? 'running' : 'stopped';
        $this->vms[$vmid]['paused'] = false;
        $this->vms[$vmid]['pid'] = $this->vms[$vmid]['status'] === 'running' ? $this->nextPid++ : null;
        $this->vms[$vmid]['booted_at'] = Carbon::now()->getTimestamp();

        return $this->upid($node, "qm{$action}", $vmid);
    }

    private function convertToTemplate(string $node, int $vmid): PromiseInterface
    {
        $this->vms[$vmid]['template'] = true;
        $this->vms[$vmid]['config']['scsi0'] = str_replace("vm-{$vmid}-disk", "base-{$vmid}-disk", (string) $this->vms[$vmid]['config']['scsi0']);

        return $this->upid($node, 'qmtemplate', $vmid);
    }

    /**
     * Within the cluster: the VM moves to the target node; local disks to targetstorage.
     *
     * @param  array<string, mixed>  $data
     */
    private function migrate(string $node, int $vmid, array $data): PromiseInterface
    {
        if ($this->failMigration !== null) {
            return $this->upid($node, 'qmigrate-fail', $vmid);
        }

        $this->vms[$vmid]['node'] = (string) $data['target'];

        if (isset($data['targetstorage'])) {
            $this->vms[$vmid]['config']['scsi0'] = (string) preg_replace('/^[^:]+:/', $data['targetstorage'].':', (string) $this->vms[$vmid]['config']['scsi0']);
        }

        return $this->upid($node, 'qmigrate', $vmid);
    }

    /**
     * A disk moved to another storage of the node; the old volume is gone.
     *
     * @param  array<string, mixed>  $data
     */
    private function moveDisk(string $node, int $vmid, array $data): PromiseInterface
    {
        $this->diskMoves[] = ['vmid' => $vmid, ...$data];
        $disk = (string) $data['disk'];

        if (in_array($disk, $this->refuseDiskMoves, true)) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "can't move {$disk} now"));
        }

        $old = (string) $this->vms[$vmid]['config'][$disk];

        if (str_contains($old, 'cloudinit') && $this->vms[$vmid]['status'] === 'running' && preg_match('/^([^:]+):([^,]+)/', $old, $volume) === 1) {
            $this->leftoverVolumes[$volume[1]][] = ['volid' => "{$volume[1]}:{$volume[2]}", 'vmid' => $vmid, 'in_use' => true];
        }
        $this->vms[$vmid]['config'][$disk] = (string) preg_replace('/^[^:]+:/', $data['storage'].':', (string) $this->vms[$vmid]['config'][$disk]);

        return $this->upid($node, 'qmmove', $vmid);
    }

    /**
     * To another cluster (installAll()): the VM, its config and firewall are
     * copied to the node behind the endpoint's host under target-vmid, in no
     * pool; disks go to target-storage, net0 to target-bridge. With delete,
     * the source is gone; otherwise it stays stopped and locked.
     *
     * @param  array<string, mixed>  $data
     */
    private function remoteMigrate(string $node, int $vmid, array $data): PromiseInterface
    {
        $this->remoteMigrations[] = ['vmid' => $vmid, ...$data];

        if ($this->failMigration !== null) {
            return $this->upid($node, 'qmigrate-fail', $vmid);
        }

        preg_match('/(?:^|,)host=([^,]+)/', (string) $data['target-endpoint'], $host);
        $target = $this->network[$host[1] ?? ''] ?? null;

        if ($target === null) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', 'no route to target endpoint'));
        }

        $newId = (int) ($data['target-vmid'] ?? $vmid);
        $vm = $this->vms[$vmid];
        // Stopping the migration puts things back as they were (stopTask()).
        $this->migrationUndo[$vmid] = [$vm, $target, $newId];
        $vm['node'] = $target->hostNodes[$host[1]] ?? $target->nodes[0];
        $vm['pool'] = null;
        $vm['status'] = ($data['online'] ?? '0') === '1' && $vm['status'] === 'running' ? 'running' : 'stopped';
        $vm['config']['scsi0'] = (string) preg_replace('/^[^:]+:[^,]+/', $data['target-storage'].":vm-{$newId}-disk-0", (string) $vm['config']['scsi0']);
        if (($data['target-bridge'] ?? '') !== '1') {
            foreach ($vm['config'] as $key => $value) {
                if (preg_match('/^net[0-9]+$/', $key) === 1 && is_string($value)) {
                    $vm['config'][$key] = (string) preg_replace('/bridge=[^,]+/', 'bridge='.$data['target-bridge'], $value);
                }
            }
        }
        $target->vms[$newId] = $vm;

        if (($data['delete'] ?? '0') === '1') {
            unset($this->vms[$vmid]);
        } else {
            $this->vms[$vmid]['status'] = 'stopped';
            $this->vms[$vmid]['config']['lock'] = 'migrate';
        }

        return $this->upid($node, 'qmigrate', $vmid);
    }

    private function addToPool(string $pool, int $vmid): PromiseInterface
    {
        if ($this->refusePool !== null) {
            return Create::promiseFor(new Psr7Response(403, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', $this->refusePool));
        }

        // Proxmox answers this for a VM in any pool, also another one.
        if (($this->vms[$vmid]['pool'] ?? null) !== null) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "VM {$vmid} is already a pool member"));
        }

        $this->vms[$vmid]['pool'] = $pool;

        return $this->ok(null);
    }

    private function snapshotList(int $vmid): PromiseInterface
    {
        if ($this->unreadableSnapshots) {
            return $this->ok(null);
        }

        $list = [];

        foreach ($this->snapshots[$vmid] ?? [] as $name => $snapshot) {
            $list[] = ['name' => $name, 'description' => $snapshot['description'], 'snaptime' => $snapshot['snaptime']];
        }

        return $this->ok([...$list, ['name' => 'current', 'description' => 'You are here!', 'running' => $this->vms[$vmid]['status'] === 'running' ? 1 : 0]]);
    }

    /**
     * A snapshot keeps the VM configuration of its time. The VM firewall
     * (options, rules, IP sets) is a file of its own that a snapshot does
     * not include (believed, docs/adr/0051 "To verify"), so a rollback
     * leaves it as it is.
     *
     * @param  array<string, mixed>  $data
     */
    private function takeSnapshot(string $node, int $vmid, array $data): PromiseInterface
    {
        if ($this->failSnapshot === null) {
            $this->snapshots[$vmid][(string) $data['snapname']] = [
                'description' => (string) ($data['description'] ?? ''),
                'snaptime' => now()->getTimestamp(),
                'config' => $this->vms[$vmid]['config'],
            ];
            $this->vms[$vmid]['config']['parent'] = (string) $data['snapname'];
        }

        return $this->upid($node, $this->failSnapshot !== null ? 'qmsnapshot-fail' : 'qmsnapshot', $vmid);
    }

    /**
     * Without RAM state, Proxmox leaves the VM stopped after a rollback.
     */
    private function rollbackSnapshot(string $node, int $vmid, string $name): PromiseInterface
    {
        $snapshot = $this->snapshots[$vmid][$name] ?? null;

        if ($snapshot === null) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "snapshot '{$name}' does not exist"));
        }

        if ($this->failSnapshot === null) {
            $this->vms[$vmid] = [
                ...$this->vms[$vmid],
                'status' => 'stopped',
                'config' => [...$snapshot['config'], 'parent' => $name],
            ];
        }

        return $this->upid($node, $this->failSnapshot !== null ? 'qmrollback-fail' : 'qmrollback', $vmid);
    }

    private function deleteSnapshot(string $node, int $vmid, string $name): PromiseInterface
    {
        if (! isset($this->snapshots[$vmid][$name])) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "snapshot '{$name}' does not exist"));
        }

        if ($this->failSnapshot === null) {
            unset($this->snapshots[$vmid][$name]);

            if (($this->vms[$vmid]['config']['parent'] ?? null) === $name) {
                $remaining = array_keys($this->snapshots[$vmid]);
                $this->vms[$vmid]['config']['parent'] = end($remaining) ?: null;
                $this->vms[$vmid]['config'] = array_filter($this->vms[$vmid]['config'], fn ($value) => $value !== null);
            }
        }

        return $this->upid($node, $this->failSnapshot !== null ? 'qmdelsnapshot-fail' : 'qmdelsnapshot', $vmid);
    }

    private function stopTask(string $upid): PromiseInterface
    {
        $this->stoppedTasks[] = $upid;
        $parts = explode(':', $upid);

        // A stopped remote migration never moved the VM: Proxmox cleans up the copy.
        if (($parts[5] ?? null) === 'qmigrate' && isset($this->migrationUndo[(int) ($parts[6] ?? 0)])) {
            [$vm, $target, $newId] = $this->migrationUndo[(int) $parts[6]];
            if ($this->stoppedMigrationLeavesTarget && $target !== $this) {
                $target->vms[$newId]['config']['lock'] = 'migrate';
            } else {
                unset($target->vms[$newId]);
            }
            unset($this->migrationUndo[(int) $parts[6]]);
            $this->vms[(int) $parts[6]] = $vm;
        }

        return $this->ok(null);
    }

    /**
     * A backup keeps the VM as it is, firewall included (vzdump backs up
     * the VM's firewall file); its notes are the template as given.
     *
     * @param  array<string, mixed>  $data
     */
    private function vzdump(string $node, array $data): PromiseInterface
    {
        $this->vzdumps[] = $data;
        $vmid = (int) $data['vmid'];

        if ($this->onVzdump !== null) {
            ($this->onVzdump)();
        }

        if ($this->failBackup === null) {
            $storage = (string) $data['storage'];
            $count = count($this->backupVolumes[$storage] ?? []);
            $vm = $this->vms[$vmid];
            $this->backupVolumes[$storage][] = [
                // Numbered by vzdump requests: unique also after backups were deleted.
                'volid' => sprintf('%s:backup/vzdump-qemu-%d-2026_10_29-01_00_%02d.vma.zst', $storage, $vmid, count($this->vzdumps) - 1),
                'vmid' => $vmid,
                'node' => $node,
                'size' => 1024 ** 3 + $count,
                'ctime' => now()->getTimestamp(),
                'notes' => (string) ($data['notes-template'] ?? ''),
                'vm' => ['config' => $vm['config'], 'firewall' => $vm['firewall'], 'rules' => $vm['rules'], 'ipset' => $vm['ipset']],
            ];
        }

        return $this->upid($node, $this->failBackup !== null ? 'vzdump-fail' : 'vzdump', $vmid);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function backupList(string $storage, array $query): PromiseInterface
    {
        $list = [];

        foreach ($this->leftoverVolumes[$storage] ?? [] as $volume) {
            if (($query['content'] ?? null) !== 'backup' && (! isset($query['vmid']) || (int) $query['vmid'] === $volume['vmid'])) {
                $list[] = ['volid' => $volume['volid'], 'vmid' => $volume['vmid'], 'content' => 'images'];
            }
        }

        foreach ($this->backupVolumes[$storage] ?? [] as $volume) {
            if ($this->backupsNeedTheirVm && ! isset($this->vms[$volume['vmid']])) {
                continue;
            }

            if (! isset($query['vmid']) || (int) $query['vmid'] === $volume['vmid']) {
                $list[] = ['volid' => $volume['volid'], 'vmid' => $volume['vmid'], 'size' => $volume['size'], 'ctime' => $volume['ctime'], 'notes' => $volume['notes'], 'content' => 'backup', 'format' => 'vma.zst'];
            }
        }

        return $this->ok($list);
    }

    private function deleteBackupVolume(string $node, string $storage, string $volid): PromiseInterface
    {
        foreach ($this->leftoverVolumes[$storage] ?? [] as $i => $volume) {
            if ($volume['volid'] === $volid) {
                if ($this->storageDeletesNeedAllocate) {
                    return Create::promiseFor(new Psr7Response(403, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "Permission check failed (/storage/{$storage}, Datastore.Allocate)"));
                }

                if ($volume['in_use']) {
                    return $this->upid($node, 'imgdelinuse-fail', $volume['vmid']);
                }

                unset($this->leftoverVolumes[$storage][$i]);
                $this->leftoverVolumes[$storage] = array_values($this->leftoverVolumes[$storage]);

                return $this->upid($node, 'imgdel', $volume['vmid']);
            }
        }
        $owner = collect($this->backupVolumes[$storage] ?? [])->firstWhere('volid', $volid);

        if ($this->backupsNeedTheirVm && $owner !== null && ! isset($this->vms[$owner['vmid']])) {
            return Create::promiseFor(new Psr7Response(403, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "Permission check failed (/vms/{$owner['vmid']}, VM.Backup)"));
        }

        if ($this->failBackup === null) {
            $this->deletedBackupVolumes[] = $volid;
            $this->backupVolumes[$storage] = array_values(array_filter($this->backupVolumes[$storage] ?? [], fn (array $volume) => $volume['volid'] !== $volid));
        }

        return $this->upid($node, $this->failBackup !== null ? 'imgdel-fail' : 'imgdel', 0);
    }

    /**
     * POST /nodes/{node}/qemu with an archive: the stopped VM (force=1) is
     * replaced by the backup, its snapshots gone; disks go to the given storage.
     *
     * @param  array<string, mixed>  $data
     */
    private function restoreBackup(string $node, array $data): PromiseInterface
    {
        $vmid = (int) $data['vmid'];
        $archive = (string) ($data['archive'] ?? '');
        $volume = collect($this->backupVolumes)->flatten(1)->firstWhere('volid', $archive);

        if (! is_array($volume)) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "can't find archive '{$archive}'"));
        }

        if (isset($this->vms[$vmid]) && ($this->vms[$vmid]['status'] === 'running' || (string) ($data['force'] ?? '0') !== '1')) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "unable to restore VM {$vmid} - VM is running or exists"));
        }

        $this->restores[] = $data;

        if ($this->restoreIdentityMismatch && isset($this->vms[$vmid]) && (string) ($data['allow-identity-mismatch'] ?? '0') !== '1') {
            return $this->upid($node, 'qmrestoreid-fail', $vmid);
        }

        if ($this->failBackup === null) {
            $config = $volume['vm']['config'];
            unset($config['parent']);

            if (isset($data['storage'])) {
                $config['scsi0'] = (string) preg_replace('/^[^:]+:/', $data['storage'].':', (string) $config['scsi0']);
            }

            $this->vms[$vmid] = [
                ...($this->vms[$vmid] ?? ['node' => $node, 'pool' => isset($data['pool']) ? (string) $data['pool'] : null, 'template' => false]),
                'status' => 'stopped',
                ...$volume['vm'],
                'config' => $config,
            ];
            unset($this->snapshots[$vmid]);
        }

        return $this->upid($node, $this->failBackup !== null ? 'qmrestore-fail' : 'qmrestore', $vmid);
    }

    private function destroyVm(string $node, int $vmid): PromiseInterface
    {
        if (is_string($lock = $this->vms[$vmid]['config']['lock'] ?? null)) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', "VM {$vmid} is locked ({$lock})"));
        }

        if ($this->destroyListFailures > 0) {
            $this->destroyListFailures--;

            return $this->upid($node, 'qmdestroyrbd-fail', $vmid);
        }

        if (($this->vms[$vmid]['status'] ?? null) === 'running') {
            $this->destroyedRunning[] = $vmid;
        }

        unset($this->vms[$vmid], $this->snapshots[$vmid]);

        return $this->upid($node, 'qmdestroy', $vmid);
    }

    private function deleteAlias(int $vmid, string $name): PromiseInterface
    {
        unset($this->vms[$vmid]['aliases'][$name]);

        return $this->ok(null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function firewallOptions(int $vmid, array $data): PromiseInterface
    {
        // Like Proxmox, a PUT changes only the options it names, or deletes those `delete` lists.
        foreach (array_filter(explode(',', (string) ($data['delete'] ?? ''))) as $key) {
            unset($this->vms[$vmid]['firewall'][$key]);
        }
        unset($data['delete']);
        $this->vms[$vmid]['firewall'] = [...$this->vms[$vmid]['firewall'], ...$data];

        return $this->ok(null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function addRule(int $vmid, array $data): PromiseInterface
    {
        if ($this->ruleAddsBeforeFailure !== null && $this->ruleAddsBeforeFailure-- <= 0) {
            return Http::response(['data' => null, 'errors' => ['rule' => 'refused']], 500);
        }

        // New rules go to the top, as Proxmox puts them without `pos`.
        array_unshift($this->vms[$vmid]['rules'], $data);

        return $this->ok(null);
    }

    private function deleteRule(int $vmid, int $pos): PromiseInterface
    {
        array_splice($this->vms[$vmid]['rules'], $pos, 1);

        return $this->ok(null);
    }

    /**
     * @param  array<string, mixed>  $vm
     * @return list<array{name: string}>
     */
    private function ipsetNames(array $vm): array
    {
        /** @var array<string, list<string>> $others */
        $others = $vm['ipsets'] ?? [];
        $names = [...($vm['ipset'] === null ? [] : ['ipfilter-net0']), ...array_keys($others)];

        return array_map(fn (string $name) => ['name' => $name], $names);
    }

    /**
     * @param  array<string, mixed>  $vm
     * @return list<string>
     */
    private function ipsetEntries(array $vm, string $name): array
    {
        /** @var list<string> */
        return $name === 'ipfilter-net0' ? ($vm['ipset'] ?? []) : ($vm['ipsets'][$name] ?? []);
    }

    private function createIpset(int $vmid, string $name): PromiseInterface
    {
        if ($name === 'ipfilter-net0') {
            $this->vms[$vmid]['ipset'] = [];
        } else {
            $this->vms[$vmid]['ipsets'][$name] = [];
        }

        return $this->ok(null);
    }

    private function deleteIpset(int $vmid, string $name): PromiseInterface
    {
        // Like Proxmox without `force`: only an empty set can be deleted.
        if ($this->ipsetEntries($this->vms[$vmid], $name) !== []) {
            return Create::promiseFor(new Psr7Response(500, ['Content-Type' => 'application/json'], '{"data":null}', '1.1', 'IPSet not empty'));
        }

        if ($name === 'ipfilter-net0') {
            $this->vms[$vmid]['ipset'] = null;
        } else {
            unset($this->vms[$vmid]['ipsets'][$name]);
        }

        return $this->ok(null);
    }

    private function removeFromIpset(int $vmid, string $cidr, string $name): PromiseInterface
    {
        $keep = fn (array $entries) => array_values(array_filter($entries, fn (string $entry) => $entry !== $cidr));

        if ($name === 'ipfilter-net0') {
            $this->vms[$vmid]['ipset'] = $keep($this->vms[$vmid]['ipset'] ?? []);
        } else {
            $this->vms[$vmid]['ipsets'][$name] = $keep($this->vms[$vmid]['ipsets'][$name] ?? []);
        }

        return $this->ok(null);
    }

    /**
     * Like Proxmox: every config key with its value, and the pending value where one waits.
     */
    private function pendingOf(int $vmid): PromiseInterface
    {
        $entries = [];

        foreach ($this->vms[$vmid]['config'] as $key => $value) {
            $entries[$key] = ['key' => $key, 'value' => $value];
        }

        foreach ($this->pending[$vmid] ?? [] as $key => $value) {
            $entries[$key] = [...($entries[$key] ?? ['key' => $key]), 'pending' => $value];
        }

        return $this->ok(array_values($entries));
    }

    private function addToIpset(int $vmid, string $cidr, string $name): PromiseInterface
    {
        if ($name === 'ipfilter-net0') {
            $this->vms[$vmid]['ipset'][] = $cidr;
        } else {
            $this->vms[$vmid]['ipsets'][$name][] = $cidr;
        }

        return $this->ok(null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resources(): array
    {
        $list = [];

        foreach ($this->vms as $vmid => $vm) {
            $list[] = [
                'vmid' => $vmid,
                'node' => $vm['node'],
                'type' => 'qemu',
                'name' => $vm['config']['name'],
                'template' => $vm['template'] ? 1 : 0,
                'status' => in_array($vm['node'], $this->offlineNodes, true) ? 'unknown' : $vm['status'],
                'pool' => $vm['pool'],
                // Proxmox lists a config lock (verified PVE 9.3.1, 2026-12-13).
                ...(isset($vm['config']['lock']) ? ['lock' => $vm['config']['lock']] : []),
                // Taken from the config where the panel set it, like Proxmox does.
                'maxcpu' => (int) ($vm['config']['cores'] ?? 2),
                'maxmem' => ($this->unknownMemory[$vmid] ?? false) ? 0 : (int) ($vm['config']['memory'] ?? 2048) * 1024 ** 2,
                'maxdisk' => ($this->unknownDiskSize[$vmid] ?? false) ? 0 : (preg_match('/size=(\d+)M/', (string) ($vm['config']['scsi0'] ?? ''), $size) === 1 ? (int) $size[1] * 1024 ** 2 : 20 * 1024 ** 3),
                // What the VM is doing (cpu, mem, netin, uptime, …), as for status/current (docs/adr/0039).
                ...array_diff_key($this->stats[$vmid] ?? [], ['status' => true]),
            ];
        }

        return $list;
    }

    private function ok(mixed $data): PromiseInterface
    {
        return Http::response(['data' => $data]);
    }
}

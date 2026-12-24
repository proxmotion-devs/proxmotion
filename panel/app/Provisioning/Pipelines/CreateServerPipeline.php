<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Domain\Apps\AppStarter;
use App\Domain\Firewall\ServerFirewalls;
use App\Domain\Servers\GuestScripts;
use App\Domain\Servers\PasswordGenerator;
use App\Domain\Servers\ServerReinstaller;
use App\Domain\Servers\ServerVerifier;
use App\Enums\CloneMode;
use App\Enums\GuestScriptEvent;
use App\Enums\OsPlatform;
use App\Enums\PowerAction;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\ProxmoxTemplate;
use App\Models\Server;
use App\Models\Task;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\LinkedClones;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\Network\ServerFirewall;
use App\Provisioning\ResourceLimits;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\Stages\StageRunner;
use App\Provisioning\VmLabels;
use App\Provisioning\VmOwnership;
use App\Proxmox\Data\BootDisk;
use App\Proxmox\Data\Upid;
use App\Proxmox\Exceptions\GuestAgentException;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\Exceptions\ProxmoxTaskFailed;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Clone → configure → grow disk → anti-spoofing → start → wait for the guest
 * agent → name the guest → guest scripts → checks from inside → active →
 * ordered app.
 *
 * Runs in stages (docs/adr/0032): waits for Proxmox tasks and the guest end
 * a run, and the next run continues there. Every stage checks Proxmox's actual
 * state first, so running the pipeline again after a failure continues where
 * it stopped instead of starting over.
 */
final readonly class CreateServerPipeline implements StagedPipeline
{
    /** The stages that build and set up a server; reinstalling runs them too. */
    public const BUILD_STAGES = ['clone', 'configure', 'resize', 'firewall', 'start', 'wait_agent', 'name_guest', 'name_guest_wait', 'guest_scripts', 'verify'];

    /**
     * Clones the panel runs at once onto one storage. Proxmox allocates every new
     * volume under the storage's lock and fails tasks that wait for it too long;
     * with 30 clones at once onto one LVM-thin storage some failed, and a failed
     * clone could leave its cloud-init volume behind (PVE 9.3.1, 2026-12-16).
     */
    public const CLONES_PER_STORAGE = 3;

    public function __construct(
        private ProxmoxClientFactory $clients,
        private NetworkConfig $network,
        private GuestScripts $guestScripts,
        private AppStarter $apps,
        private LinkedClones $linkedClones,
        private PowerPipeline $power,
        private StageRunner $stages,
        private ServerVerifier $verifier,
        private ServerFirewall $firewallRules,
        private PasswordGenerator $passwords,
    ) {}

    public function stages(): array
    {
        return ['provision', 'discard', 'destroy', ...self::BUILD_STAGES, 'finish'];
    }

    public function runStage(Task $task, string $stage): ?int
    {
        $server = $task->server;
        // Rebuild from scratch (docs/adr/0032 §7): the half-built VM goes first.
        $fresh = ($task->input['fresh'] ?? false) === true;

        return match ($stage) {
            'provision' => $this->provision($server),
            'discard' => $fresh ? $this->discard($task, $server) : null,
            'destroy' => $fresh ? $this->destroyOldVm($task, $server) : null,
            'finish' => $this->finish($task, $server),
            default => $this->runBuildStage($task, $stage),
        };
    }

    /**
     * Whether a Proxmox QEMU config belongs to this server: its notes name
     * the server, which the clone writes already (startClone()).
     *
     * @param  array<string, mixed>|null  $config
     */
    public static function isOwnedConfig(?array $config, Server $server): bool
    {
        // A VM of another server with the same name (hostname) is never this one's.
        if (self::belongsToAnotherServer($config, $server) || ($config !== null && VmOwnership::isTemplate($config))) {
            return false;
        }

        // Not by its name: another VM may carry the same hostname; the panel's clones name
        // their server in their notes from the start (startClone()).
        return $config === null
            || str_contains(is_string($config['description'] ?? null) ? $config['description'] : '', "Server {$server->uuid}");
    }

    /**
     * Whether a Proxmox QEMU config is that of another of the panel's servers
     * (its notes name another server's uuid), e.g. after its VMID was taken
     * again on Proxmox: never deleted or reinstalled over in this server's name.
     *
     * @param  array<string, mixed>|null  $config
     */
    public static function belongsToAnotherServer(?array $config, Server $server): bool
    {
        $named = self::namedServers($config);

        return $named !== [] && ! in_array(strtolower($server->uuid), $named, true);
    }

    /**
     * The servers the VM's notes say it was made for, in lower case. Only the
     * panel's own markers (VmLabels, containers' marker), so an
     * administrator's note mentioning a uuid never locks a server out.
     *
     * @param  array<string, mixed>|null  $config
     * @return list<string>
     */
    public static function namedServers(?array $config): array
    {
        $notes = is_string($config['description'] ?? null) ? $config['description'] : '';

        return preg_match_all('/(?:Managed by Proxmotion\. Server|Proxmotion server) ([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', $notes, $matches) > 0
            ? array_map(strtolower(...), $matches[1])
            : [];
    }

    /**
     * Refuse to stop or delete a VM that is not the server's
     * (App\Provisioning\VmOwnership): another server's, or one the panel
     * never made (another MAC address and no notes naming the server).
     *
     * @param  array<string, mixed>|null  $config
     *
     * @throws ForeignVm
     */
    private static function assertDeletable(?array $config, Server $server): void
    {
        try {
            app(VmOwnership::class)->assertConfig($config, $server);
        } catch (ForeignVm) {
            throw ForeignVm::at($server->vmid);
        }
    }

    /**
     * Stop a half-built VM before it is deleted, but only one the panel
     * created for this server.
     *
     * @throws ForeignVm
     */
    private function discard(Task $task, Server $server): ?int
    {
        $config = $this->clients->forCluster($server->cluster)->qemu($server->node->name)->config($server->vmid);

        if (! self::isOwnedConfig($config, $server)) {
            throw ForeignVm::at($server->vmid);
        }

        // Before anything is deleted: a server moved away from its template's node cannot be cloned again there.
        if ($server->osTemplate !== null && ! $server->osTemplate->clonableOnto($server)) {
            throw new ProvisioningException(ServerReinstaller::REMOTE_TEMPLATE);
        }

        return $this->stopOldVm($task, $server);
    }

    /**
     * Stop the server's VM, if it has one, and remember its net0, whose MAC
     * address the new VM keeps (task input previous_net0). Reinstalling and
     * rebuilding from scratch run this before destroyOldVm().
     */
    public function stopOldVm(Task $task, Server $server): ?int
    {
        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);
        $config = $qemu->config($server->vmid);

        if ($config === null) {
            return null;
        }

        self::assertDeletable($config, $server);

        $task->rememberInput('previous_net0', is_string($config['net0'] ?? null) ? $config['net0'] : null);
        $client->taskWaiter()->waitForVm($server->node->name, $server->vmid);

        if ($task->stageValue('stop_sent') !== true && $qemu->status($server->vmid)['status'] === 'running') {
            // The disks are deleted next, so a clean shutdown gains nothing.
            $client->taskWaiter()->wait($qemu->power($server->vmid, 'stop'), timeoutSeconds: 120);
            $task->rememberForStage(['stop_sent' => true]);
        }

        // Proxmox HA stops a VM it manages a few seconds after the task.
        $delay = $this->stages->until($task, fn () => $qemu->status($server->vmid)['status'] !== 'running', 120, 'The server was still running :seconds seconds after it was stopped.');

        if ($delay === null) {
            $task->completeStep('stop');
        }

        return $delay;
    }

    /**
     * Delete the server's VM and its disks, if it has one.
     *
     * @return int|null null once it is gone, else the seconds until the next check
     */
    public function destroyOldVm(Task $task, Server $server): ?int
    {
        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);

        $delay = $this->stages->proxmoxTask(
            $task,
            $client,
            function () use ($qemu, $server) {
                $config = $qemu->config($server->vmid);

                self::assertDeletable($config, $server);

                return $config !== null ? $qemu->destroy($server->vmid) : null;
            },
            timeoutSeconds: 600,
        );

        if ($delay === null) {
            // Its snapshots went with the VM (docs/adr/0051 §3).
            $server->snapshots()->delete();
            $task->completeStep('destroy');
        }

        return $delay;
    }

    private function provision(Server $server): null
    {
        $server->forceFill(['status' => ServerStatus::Provisioning])->save();

        return null;
    }

    private function finish(Task $task, Server $server): null
    {
        $server->forceFill(['status' => ServerStatus::Active, 'provisioned_at' => now()])->save();

        // The app it was ordered with (ADR 0004): never fails the server.
        $this->apps->startOrdered($task, $server);

        return null;
    }

    /**
     * One of BUILD_STAGES. A reinstall keeps the MAC address of the VM it
     * deleted through the task input previous_net0.
     *
     * @return int|null null once the stage is done, else the seconds until it should run again
     */
    public function runBuildStage(Task $task, string $stage): ?int
    {
        $server = $task->server;

        return match ($stage) {
            'clone' => $this->cloneVm($task, $server),
            'configure' => $this->configure($task, $server),
            'resize' => $this->growDisk($task, $server),
            'firewall' => $this->firewall($task, $server),
            'start' => $this->start($task, $server),
            // Active only once the new system's guest agent answers, and on Windows once
            // setup has finished, on Linux once cloud-init has (or the wait times out, ADR 0004).
            'wait_agent' => $this->waitForAgent($task, $server, setup: true, step: 'wait_agent'),
            // A VM named after its address (servers named from a template before docs/adr/0031 §2a changed): the hostname inside the guest.
            'name_guest' => $this->nameGuest($task, $server),
            'name_guest_wait' => ($task->input['renamed_with_restart'] ?? false) === true
                ? $this->waitForAgent($task, $server, setup: false, step: null)
                : null,
            // Additional addresses and the template's script (ADR 0009, 0010).
            'guest_scripts' => $this->afterInstall($task, $server),
            // Addresses, gateways, DNS, hostname and disk from inside: a failed check only warns (docs/adr/0032 §6).
            'verify' => $this->verify($task, $server),
            default => throw new RuntimeException("Unknown stage {$stage}."),
        };
    }

    private function afterInstall(Task $task, Server $server): null
    {
        $this->setChosenPassword($task, $server);
        $this->guestScripts->afterInstall($task, $server);

        return null;
    }

    private function verify(Task $task, Server $server): null
    {
        $this->verifier->verifyStep($task, $server, growDisk: true);

        return null;
    }

    private function cloneVm(Task $task, Server $server): ?int
    {
        $client = $this->clients->forCluster($server->cluster);

        if ($task->stageValue('upid') === null && ($existing = $client->qemu($server->node->name)->config($server->vmid)) !== null) {
            if (! self::isOwnedConfig($existing, $server)) {
                throw ForeignVm::at($server->vmid);
            }

            $task->completeStep('clone', 'VM already exists.');

            return null;
        }

        // Not on this node: a VM or container on another node of the cluster may hold the VMID now.
        if ($task->stageValue('upid') === null && ! $client->cluster()->isVmidFree($server->vmid)) {
            throw ForeignVm::refused($server->vmid);
        }

        try {
            $delay = $task->stageValue('upid') === null
                ? $this->startWithinStorageSlots($task, $server, fn () => $this->stages->proxmoxTask($task, $client, fn () => $this->startClone($task, $server), timeoutSeconds: 1800))
                : $this->stages->proxmoxTask($task, $client, fn () => $this->startClone($task, $server), timeoutSeconds: 1800);
        } catch (ProxmoxTaskFailed $e) {
            throw self::leftVolumeBehind($e, $server) ?? $e;
        }

        if ($delay === null) {
            $message = $task->stageValue('message');
            $retries = $task->stageValue('lock_retries');
            $task->completeStep('clone', trim((is_string($message) ? $message : '').(is_int($retries) ? " Started again {$retries} time(s) after Proxmox's storage lock timed out." : '')) ?: null);
        }

        return $delay;
    }

    /**
     * Start the clone only while fewer than CLONES_PER_STORAGE clones of the panel run
     * onto the same storage (shared storages count across their cluster), else wait.
     *
     * @param  \Closure(): ?int  $start
     */
    private function startWithinStorageSlots(Task $task, Server $server, \Closure $start): ?int
    {
        $storage = $server->storage()->first();

        if ($storage === null) {
            return $start();
        }

        $key = $storage->is_shared ? "cluster:{$server->cluster_id}:{$storage->name}" : "storage:{$storage->id}";
        $lock = Cache::lock("proxmotion:clone-slots:{$key}", 60);

        if (! $lock->get()) {
            return 5;
        }

        try {
            $running = Task::query()
                ->whereKeyNot($task->id)
                ->where('status', TaskStatus::Running)
                ->where('stage', 'clone')
                ->whereNotNull('stage_state->upid')
                ->whereHas('server.storage', fn ($query) => $storage->is_shared
                    ? $query->where('name', $storage->name)->whereHas('node', fn ($node) => $node->where('cluster_id', $server->cluster_id))
                    : $query->whereKey($storage->id))
                ->count();

            return $running >= self::CLONES_PER_STORAGE ? 10 : $start();
        } finally {
            $lock->release();
        }
    }

    /**
     * A clone Proxmox failed may leave a volume it had made, which no VM owns and
     * which fails every later clone under that VMID ("lvcreate 'pve/vm-163-cloudinit'
     * error: Logical Volume ... already exists", after a storage lock timeout,
     * PVE 9.3.1). The panel's token may not delete it, so name it for an administrator.
     */
    private static function leftVolumeBehind(ProxmoxTaskFailed $failure, Server $server): ?ProvisioningException
    {
        if (! preg_match('/(vm-'.$server->vmid.'-[A-Za-z0-9_.-]+)"? already exists/', $failure->getMessage(), $match)) {
            return null;
        }

        return new ProvisioningException(
            'Proxmox left the volume :volume of an earlier failed clone on :storage, and no VM owns it. Delete it on node :node (pvesm free :storage::volume), then retry.',
            ['volume' => $match[1], 'storage' => (string) $server->storage?->name, 'node' => $server->node->name],
        );
    }

    /**
     * Linked clones when the template asks for them and the storage allows it,
     * otherwise a full clone with the reason on the step (docs/adr/0027).
     */
    private function startClone(Task $task, Server $server): Upid
    {
        $client = $this->clients->forCluster($server->cluster);
        // The template on the server's node, else one Proxmox clones to it (on shared storage, ProxmoxTemplate::clonableTo()).
        $osTemplate = $server->osTemplate ?? throw ProvisioningException::noTemplate();
        $templates = $osTemplate->proxmoxTemplates()
            ->where('cluster_id', $server->cluster_id)
            ->with('node.storages')
            ->get();
        $storage = $server->storage()->first();
        $template = $templates->firstWhere('node_id', $server->node_id)
            ?? ($storage === null ? null : $templates->first(fn (ProxmoxTemplate $candidate) => $candidate->clonableTo($server->node, $storage)))
            ?? $templates->first()
            ?? throw new ProvisioningException('The OS template has no Proxmox template on this cluster.');

        $source = $client->qemu($template->node->name);
        $clone = fn (bool $full) => $source->clone(
            templateVmid: $template->vmid,
            newVmid: $server->vmid,
            name: $server->vmName(),
            // The clone names its server from the start, so it is known as the server's own
            // before the configure step writes the rest (VmOwnership, isOwnedConfig()).
            description: VmLabels::description($server),
            storage: $server->storage?->name,
            pool: $server->cluster->resource_pool,
            targetNode: $server->node->name,
            full: $full,
            // A full clone onto a file storage keeps the template's raw format, and Proxmox
            // snapshots no raw file ("snapshot feature is not available", PVE 9.3.1, 2026-12-09).
            format: $storage?->storesImageFiles() === true ? 'qcow2' : null,
        );

        $message = null;
        $upid = null;

        if ($osTemplate->clone_mode === CloneMode::Linked) {
            $reason = $this->linkedClones->unavailableReason($server, $template, $source->config($template->vmid) ?? []);

            if ($reason === null) {
                try {
                    $upid = $clone(false);
                    $message = "Linked clone of template {$template->vmid}.";
                } catch (ProxmoxRequestFailed $e) {
                    if (StageRunner::workerNotStarted($e)) {
                        throw $e;
                    }

                    $reason = "Proxmox refused a linked clone: {$e->getMessage()}";
                }
            }

            $message ??= "Full clone: {$reason}";
        }

        $upid ??= $clone(true);
        $task->rememberForStage(['message' => $message]);

        return $upid;
    }

    private function configure(Task $task, Server $server): null
    {
        $qemu = $this->clients->forCluster($server->cluster)->qemu($server->node->name);
        $current = $qemu->config($server->vmid) ?? [];
        $previousNet0 = is_string($task->input['previous_net0'] ?? null) ? $task->input['previous_net0'] : null;
        $preservedNet0 = ($task->type === TaskType::Reinstall || ($task->input['fresh'] ?? false) === true) && $server->mac_address !== null
            ? "virtio={$server->mac_address}"
            : null;
        $net0 = $previousNet0 ?? $preservedNet0 ?? (is_string($current['net0'] ?? null) ? $current['net0'] : null);

        // A template whose card was left disconnected must not give a server without a
        // network, also when a failed creation is rebuilt: its VM may still have the
        // template's card. A reinstall keeps a card an administrator disconnected.
        if ($net0 !== null && $task->type === TaskType::Create) {
            $net0 = preg_replace('/,\s*link_down=[^,]*/i', '', $net0);
        }

        // The deleted VM's real net0 MAC wins over the one stored for card 0: an
        // administrator may have changed it in Proxmox, and licences or DHCP leases
        // follow it (ADR 0076).
        $previousMac = $previousNet0 !== null ? $this->network->macAddress(['net0' => $previousNet0]) : null;
        if ($previousMac !== null) {
            $cards = $server->network_cards ?? [];
            if (isset($cards[0]) && strcasecmp((string) ($cards[0]['mac'] ?? ''), $previousMac) !== 0) {
                $cards[0]['mac'] = $previousMac;
                $server->forceFill(['network_cards' => $cards])->save();
            }
        }

        $params = [
            'name' => $server->vmName(),
            'description' => VmLabels::description($server),
            'cores' => $server->cpu_cores,
            'sockets' => 1,
            'memory' => $server->memory_mib,
            'onboot' => 1,
            'agent' => 'enabled=1',
            // The account the password goes to: root, or Administrator on Windows, where
            // Cloudbase-Init's own `username` decides and the field only labels the VM.
            'ciuser' => $this->guestScripts->platform($server)->administrator(),
            'ciupgrade' => 0,
            ...$this->network->proxmoxParams($server, ['net0' => $net0] + $current),
        ];

        if ($server->root_password !== null) {
            $params['cipassword'] = $this->cloudInitPassword($task, $server, $server->root_password);
        }

        if ($server->ssh_keys !== null && trim($server->ssh_keys) !== '') {
            // Proxmox expects the keys URL-encoded inside the (form-encoded) request.
            $params['sshkeys'] = rawurlencode(trim($server->ssh_keys));
        }

        // CPU and disk limits (docs/adr/0034); the disk is the clone's, grown later.
        $limits = ResourceLimits::of($server)->proxmoxConfig($current);
        $qemu->updateConfig($server->vmid, [...$params, ...$limits['params']], $limits['delete']);

        // Proxmox generates the MAC address on clone; record the one the VM really has.
        $config = $qemu->config($server->vmid) ?? [];
        (new NetworkCards)->recordMacs($server, $config);
        $task->completeStep('configure', VmLabels::applyTags($qemu, $server));

        return null;
    }

    /**
     * The password Proxmox puts into cloud-init. Linux VMs get it hashed,
     * which always fits; Windows VMs unhashed in the user data, which
     * Cloudbase-Init cannot read when the password does not fit YAML
     * (PasswordGenerator::fitsCloudInit()): it then fails its UserDataPlugin
     * at every boot. Those get a temporary password, kept as the task's
     * secret, and setChosenPassword() sets the server's own through the guest
     * agent once setup has finished.
     */
    private function cloudInitPassword(Task $task, Server $server, string $password): string
    {
        if ($this->guestScripts->platform($server) !== OsPlatform::Windows || PasswordGenerator::fitsCloudInit($password)) {
            return $password;
        }

        if ($task->secret === null) {
            $task->forceFill(['secret' => $this->passwords->temporary()])->save();
        }

        return (string) $task->secret;
    }

    /**
     * The server's password in place of the temporary one cloudInitPassword()
     * gave Proxmox, set like a password reset: by the template's password
     * script, or else by the agent. If that fails, the server keeps the
     * temporary password, which the billing system may then fetch once.
     */
    private function setChosenPassword(Task $task, Server $server): void
    {
        $temporary = $task->secret;

        if ($temporary === null || $server->root_password === null) {
            return;
        }

        try {
            if ($this->guestScripts->has($server, GuestScriptEvent::PasswordReset)) {
                $this->guestScripts->run($task, $server, GuestScriptEvent::PasswordReset, input: $server->root_password."\n");
            } else {
                $agent = $this->clients->forCluster($server->cluster)->guestAgent($server->node->name);

                if (! $agent->ping($server->vmid)) {
                    throw GuestAgentException::notReachable($server->vmid);
                }

                $agent->setUserPassword($server->vmid, $this->guestScripts->platform($server)->administrator(), $server->root_password);
            }

            $task->completeStep('set_password', 'The password cannot go into Cloudbase-Init\'s user data: set through the guest agent.');
        } catch (ProxmoxException $e) {
            $server->forceFill(['root_password' => $temporary, 'root_password_unrevealed' => true])->save();
            $task->completeStep('set_password', "Could not set the password through the guest agent ({$e->getMessage()}): the server keeps a generated one, which the billing system can fetch once.");
        } finally {
            $task->forceFill(['secret' => null])->save();
        }
    }

    private function growDisk(Task $task, Server $server): ?int
    {
        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);

        $larger = null;

        $delay = $this->stages->proxmoxTask($task, $client, function () use ($server, $qemu, &$larger): ?Upid {
            $disk = BootDisk::fromConfig($qemu->config($server->vmid) ?? []) ?? throw new ProvisioningException('Could not find the boot disk of the VM.');

            if ($disk->sizeMib > $server->disk_mib) {
                $larger = $disk->sizeMib;
            }

            return $disk->sizeMib < $server->disk_mib ? $qemu->resize($server->vmid, $disk->key, $server->disk_mib) : null;
        }, timeoutSeconds: 600);

        if ($delay === null) {
            // Proxmox never shrinks a disk: a template's disk larger than the
            // server's stays so, and the server records it (like a smaller
            // package keeps a disk's size), or every sync reports a drift.
            if ($larger !== null) {
                $ordered = $server->disk_mib;
                $server->forceFill(['disk_mib' => $larger])->save();
                $task->completeStep('resize', sprintf(
                    "The template's disk (%s GiB) is larger than the %s GiB ordered: the server keeps %s GiB.",
                    round($larger / 1024, 1),
                    round($ordered / 1024, 1),
                    round($larger / 1024, 1),
                ));
            } else {
                $task->completeStep('resize');
            }
        }

        return $delay;
    }

    private function firewall(Task $task, Server $server): null
    {
        $qemu = $this->clients->forCluster($server->cluster)->qemu($server->node->name);
        // The clone carries the template's firewall file (rules, IP set entries,
        // aliases): only what the panel writes may stay on the new VM.
        $qemu->removeLeftoverFirewall($server->vmid);
        $this->network->applyAntiSpoofing($server, $qemu);
        // A reinstall onto the other platform: SSH ⇄ RDP (docs/adr/0035 §3).
        $note = $task->type === TaskType::Reinstall ? ServerFirewalls::followPlatform($server) : null;

        // The panel's rules: isolation (docs/adr/0034), DHCP, the server's firewall (docs/adr/0035).
        // The panel made this VM, also for an adopted server being reinstalled:
        // it gets the rules and an input policy, never Proxmox's default DROP alone.
        $this->firewallRules->apply($qemu, $server, always: true, changing: true);
        $task->completeStep('firewall', $note);

        return null;
    }

    private function start(Task $task, Server $server): ?int
    {
        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);

        $delay = $this->stages->proxmoxTask(
            $task,
            $client,
            fn () => $qemu->status($server->vmid)['status'] !== 'running' ? $qemu->power($server->vmid, 'start') : null,
            timeoutSeconds: 300,
        );

        if ($delay === null) {
            $task->completeStep('start');
        }

        return $delay;
    }

    /**
     * One check of the guest agent (GuestScripts::checkReady()); what the
     * wait remembers is kept on the task between runs.
     */
    private function waitForAgent(Task $task, Server $server, bool $setup, ?string $step): ?int
    {
        $state = $task->stage_state ?? [];
        $delay = $this->guestScripts->checkReady($task, $server, $state, $setup, step: $step);
        $task->rememberForStage($state);

        return $delay;
    }

    /**
     * A server named from its location's template before 2026-10-20 may have
     * its address as VM name (docs/adr/0031 §2a), from which cloud-init and
     * Cloudbase-Init took the hostname inside the guest: the hostname script
     * sets the real one. Every other VM is named after the hostname, which
     * cloud-init and Cloudbase-Init set themselves, so this does nothing. Windows
     * applies it at its next restart, done here; the next stage waits for its
     * agent again. A failing script leaves a note. Custom scripts bound to
     * hostname changes do not run: the hostname is the one the server was
     * ordered with (on Windows not even in use before the restart), and those
     * bound to the post-install script run later (docs/adr/0043).
     */
    private function nameGuest(Task $task, Server $server): null
    {
        $task->rememberInput('renamed_with_restart', null);

        if ($server->vm_name === null || $server->vm_name === $server->hostname) {
            return null;
        }

        if (! $this->guestScripts->runEvent($task, $server, GuestScriptEvent::HostnameChanged)
            || $this->guestScripts->platform($server) !== OsPlatform::Windows) {
            return null;
        }

        $this->power->power($task, PowerAction::Reboot);
        $task->rememberInput('renamed_with_restart', true);

        return null;
    }
}

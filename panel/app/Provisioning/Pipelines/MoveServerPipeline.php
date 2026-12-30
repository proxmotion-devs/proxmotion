<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Domain\Infrastructure\FirewallChecker;
use App\Domain\Servers\GuestScripts;
use App\Domain\Servers\ServerVerifier;
use App\Domain\Settings\PanelSettings;
use App\Enums\GuestScriptEvent;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Jobs\StopMoveMigration;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Task;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\IpAllocator;
use App\Provisioning\Moves\ServerMover;
use App\Provisioning\Moves\TargetFingerprint;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\Network\ServerFirewall;
use App\Provisioning\Stages\HandlesDeadline;
use App\Provisioning\Stages\HasOwnDeadline;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\Stages\StageRunner;
use App\Provisioning\VmLabels;
use App\Provisioning\VmOwnership;
use App\Proxmox\Data\RemoteEndpoint;
use App\Proxmox\Data\Upid;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Moves a server to another node, cluster or location (docs/adr/0037 §7).
 * Within a cluster Proxmox's migrate moves the VM; to another cluster
 * remote_migrate copies it with the target's incoming move token and deletes
 * the source once it succeeded. Then the server is recorded at the target,
 * the moved VM is put into the target's resource pool, its copied firewall is
 * written again for the target, and after a move to another location its new
 * addresses are applied before and after it starts.
 *
 * Runs in stages (docs/adr/0032); a stage that does not apply to the kind of
 * move does nothing. Every stage looks at what is done first, so a move whose
 * later stage failed can be finished by a new task for the same move.
 */
final readonly class MoveServerPipeline implements HandlesDeadline, HasOwnDeadline, StagedPipeline
{
    /** How long a stopped migration may take to clean up and release the VM's lock. */
    private const int STOP_SECONDS = 300;

    public function __construct(
        private ProxmoxClientFactory $clients,
        private StageRunner $stages,
        private IpAllocator $ips,
        private NetworkConfig $network,
        private ServerFirewall $firewallRules,
        private FirewallChecker $firewall,
        private GuestScripts $guestScripts,
        private ServerVerifier $verifier,
        private ServerMover $mover,
        private TargetFingerprint $fingerprints,
    ) {}

    public function stages(): array
    {
        return ['check', 'shutdown', 'migrate', 'record', 'adopt', 'configure', 'firewall', 'start', 'wait_agent', 'addresses', 'verify', 'finish'];
    }

    public function deadlineMinutes(): int
    {
        return (int) PanelSettings::get('move_deadline_minutes');
    }

    public function runStage(Task $task, string $stage): ?int
    {
        $move = $task->move ?? throw new RuntimeException('The move of this task is missing.');
        $kind = $move->kind;
        $location = $kind === ServerMoveKind::Location;
        // A stopped server stays stopped; one that ran is started again after a move to another location.
        $running = $move->was_running === true;

        return match ($stage) {
            'check' => $this->check($task, $move),
            'shutdown' => $location && $running ? $this->shutdown($task, $move) : null,
            'migrate' => $this->migrate($task, $move),
            'record' => $this->record($task, $move),
            'adopt' => $kind->crossesClusters() ? $this->adopt($task, $move) : null,
            'configure' => $location ? $this->configure($task, $move) : null,
            'firewall' => $kind->crossesClusters() ? $this->writeFirewall($task, $move) : null,
            'start' => $location && $running ? $this->start($task, $move) : null,
            'wait_agent' => $location && $running ? $this->waitForAgent($task, $move) : null,
            'addresses' => $location ? $this->applyAddresses($task, $move) : null,
            'verify' => $running ? $this->verify($task, $move) : null,
            'finish' => $this->finish($task, $move),
            default => throw new RuntimeException("Unknown stage {$stage}."),
        };
    }

    /**
     * The VM is still on its node and the target VMID still free; whether it
     * runs decides a live move. Nothing to check once Proxmox moved it.
     *
     * @throws ProxmoxException
     */
    private function check(Task $task, ServerMove $move): null
    {
        $move->forceFill(['status' => ServerMoveStatus::Running])->save();

        if ($move->migrated_at !== null) {
            return null;
        }

        $qemu = $this->source($move)->qemu($move->sourceNode->name);

        if ($qemu->config($move->source_vmid) === null) {
            throw new ProvisioningException('The VM of the server is no longer on its node.');
        }

        if ($move->kind->crossesClusters() && ! $this->target($move)->cluster()->isVmidFree($move->target_vmid)) {
            throw new ProvisioningException('VMID :vmid is no longer free on the target cluster. Start the move again.', ['vmid' => (string) $move->target_vmid]);
        }

        // Before a shutdown: a fingerprint that does not fit the target node fails the copy anyway.
        if ($move->kind->crossesClusters()) {
            $this->fingerprints->for($move->targetCluster, $move->targetNode, $this->target($move));
        }

        $move->forceFill(['was_running' => $qemu->status($move->source_vmid)['status'] === 'running'])->save();
        $task->completeStep('check');

        return null;
    }

    /**
     * A move to another location copies the disks of a stopped VM: a clean
     * shutdown first. A guest that does not stop fails the move, and nothing changed.
     */
    private function shutdown(Task $task, ServerMove $move): ?int
    {
        if ($move->migrated_at !== null) {
            return null;
        }

        $client = $this->source($move);
        $qemu = $client->qemu($move->sourceNode->name);

        if ($task->stageValue('shutdown_sent') !== true) {
            $delay = $this->stages->proxmoxTask(
                $task,
                $client,
                fn () => $qemu->status($move->source_vmid)['status'] === 'running' ? $qemu->power($move->source_vmid, 'shutdown', forceStop: false) : null,
                timeoutSeconds: 300,
            );

            if ($delay !== null) {
                return $delay;
            }

            $task->rememberForStage(['shutdown_sent' => true]);
        }

        // Proxmox HA shuts down a VM it manages after the task.
        $delay = $this->stages->until($task, fn () => $qemu->status($move->source_vmid)['status'] !== 'running', 300, 'The server was still running :seconds seconds after it was shut down.');

        if ($delay === null) {
            $task->completeStep('shutdown');
        }

        return $delay;
    }

    /**
     * Proxmox moves the VM. A failed move to another location starts the
     * stopped VM again, so the server is as it was.
     *
     * @throws ProxmoxException
     */
    private function migrate(Task $task, ServerMove $move): ?int
    {
        if ($move->migrated_at !== null) {
            return null;
        }

        $client = $this->source($move);

        if ($task->stageValue('upid') === null) {
            $task->startStep('migrate');
        }

        try {
            // The move's deadline ends a migration that takes too long (deadlineExceeded()),
            // so its own wait is longer and never fires first.
            $delay = $this->stages->proxmoxTask($task, $client, function () use ($task, $move): Upid {
                try {
                    return $this->startMigration($move);
                } catch (ProxmoxUnreachable $e) {
                    // The migration may have started without its UPID: the task fails, and the
                    // move holds its target until StopMoveMigration has found out (TaskFailer).
                    if ($e->maybeSent) {
                        $task->rememberForStage(['start_unknown' => true]);
                    }

                    throw $e;
                }
            }, timeoutSeconds: ($this->deadlineMinutes() + 60) * 60);
        } catch (ProxmoxUnreachable $e) {
            // The copy may go on: run again (StageRunner::retryAfterUnreachable()), never started again here.
            throw $e;
        } catch (ProxmoxException|ProvisioningException $e) {
            // A read that did not get through to the node: the stage runs again, with the VM still off.
            if ($e instanceof ProxmoxRequestFailed && $e->notForwarded()) {
                throw $e;
            }

            // Also when the panel itself refused the copy after the shutdown (target VMID taken, wrong fingerprint).
            if ($move->kind === ServerMoveKind::Location && $move->was_running === true) {
                $this->startAgain($client, $move);
            }

            throw $e;
        }

        if ($delay === null) {
            $move->forceFill(['migrated_at' => now()])->save();
            $task->completeStep('migrate', "VM {$move->target_vmid} on {$move->targetNode->name} ({$move->targetCluster->name}).");
        }

        return $delay;
    }

    /**
     * A move that ran out of time before Proxmox copied the VM. A migration
     * still running is stopped and waited for, so the VM never moves after
     * the panel gave up on the move (the target VMID it held is released and
     * the panel keeps the server where it was). A copy that succeeded after
     * all is recorded instead, so *Finish the move* finishes it; the source
     * VM is gone then and must not be started. A move to another location
     * shut its server down: once the copy is over, the source VM is started
     * again.
     */
    public function deadlineExceeded(Task $task, string $stage): void
    {
        $move = $task->move;

        if ($stage !== 'migrate' || $move === null) {
            return;
        }

        if ($move->migrated_at !== null) {
            $move->settled();

            return;
        }

        $client = $this->source($move);

        // The request that starts the migration was lost: whether it started is found out first.
        if (! is_string($task->stageValue('upid')) && $task->stageValue('start_unknown') === true) {
            $moved = $this->findMigration($task, $move, $client);

            if ($moved === null) {
                return;
            }

            if ($moved) {
                $this->copied($task, $move);
                $move->settled();

                return;
            }
        }

        $upid = $task->stageValue('upid');
        $upid = is_string($upid) ? Upid::parse($upid) : null;

        if ($upid !== null) {
            try {
                if (! $client->taskWaiter()->check($upid)) {
                    $client->tasks()->stop($upid);
                    // It holds the VM's lock until Proxmox has cleaned up the copy.
                    $client->taskWaiter()->wait($upid, timeoutSeconds: self::STOP_SECONDS);
                }

                $this->copied($task, $move);
                $move->settled();

                return;
            } catch (ProxmoxUnreachable) {
                // Whether the copy finished is not known: leave the source VM alone.
                return;
            } catch (ProxmoxException) {
                // A failed or stopped copy is over, unless it is still running after the stop.
                try {
                    if ($client->tasks()->status($upid)['running']) {
                        return;
                    }
                } catch (ProxmoxException) {
                    return;
                }

                // Over without moving the VM: nothing of Proxmox is left to wait for.
                $task->rememberForStage(['upid' => null, 'upid_deadline' => null]);
            }
        }

        $task->rememberForStage(['start_unknown' => null]);

        // A remote migration stopped from the source cannot clean up the target: the tunnel is
        // gone, so the incoming VM stays there locked (`lock: migrate`, QEMU waiting for the
        // memory), which only root may stop or delete (PVE 9.3.1, 2026-12-17). The target VMID,
        // addresses and capacity stay held until an administrator removed it.
        // The task's other markers are cleared above, so the leftover is
        // remembered on its own: a move failed now must keep settling.
        if ($move->kind->crossesClusters() && ! $this->targetFree($move)) {
            $task->rememberForStage(['target_leftover' => true]);

            return;
        }

        $task->rememberForStage(['target_leftover' => null]);

        if ($move->kind === ServerMoveKind::Location && $move->was_running === true) {
            $this->startAgain($client, $move);
        }

        $move->settled();
    }

    /**
     * Whether the target cluster holds no VM under the move's target VMID
     * after a copy that did not move the VM; a leftover is named in the
     * move's error once, for an administrator to remove as root.
     */
    private function targetFree(ServerMove $move): bool
    {
        try {
            $config = $this->target($move)->qemu($move->targetNode->name)->config($move->target_vmid);
        } catch (ProxmoxException) {
            return false;
        }

        if ($config === null) {
            return true;
        }

        $vmid = $move->target_vmid;
        $note = "The stopped migration left VM {$vmid} on {$move->targetNode->name} ({$move->targetCluster->name}): "
            ."if it is locked, only root can remove it (qm unlock {$vmid}, qm stop {$vmid}, qm destroy {$vmid} on that node). "
            .'Its VMID, addresses and capacity stay held until it is gone.';

        if (! str_contains((string) $move->error, $note)) {
            $error = rtrim((string) $move->error);
            $glue = $error === '' ? '' : (preg_match('/[.!?]$/', $error) === 1 ? ' ' : '. ');
            $move->forceFill(['error' => $error.$glue.$note])->save();
        }

        return false;
    }

    /**
     * After a lost request to start the migration: its Proxmox task if it
     * runs (remembered as the stage's UPID, false), true when the VM is
     * already at its target, false when it is still on its node and nothing
     * moves it, null while that is not known (Proxmox unreachable).
     */
    private function findMigration(Task $task, ServerMove $move, ProxmoxClient $client): ?bool
    {
        try {
            foreach ($client->tasks()->activeForVm($move->sourceNode->name, $move->source_vmid) as $active) {
                if (str_contains($active->type, 'migrate')) {
                    $task->rememberForStage(['upid' => $active->value, 'start_unknown' => null]);

                    return false;
                }
            }

            if ($client->qemu($move->sourceNode->name)->config($move->source_vmid) !== null) {
                if ($move->kind->crossesClusters() && $this->target($move)->qemu($move->targetNode->name)->config($move->target_vmid) !== null) {
                    return null;
                }

                return false;
            }

            $config = $this->target($move)->qemu($move->targetNode->name)->config($move->target_vmid);

            if ($config === null) {
                return null;
            }

            app(VmOwnership::class)->assertConfig($config, $move->server);

            return true;
        } catch (ProxmoxException|ForeignVm) {
            return null;
        }
    }

    /**
     * Before an administrator marks a move failed while its copy may still
     * be running: Proxmox is asked once, without waiting (HTTP requests never
     * wait on Proxmox, AGENTS.md §3.3). A copy that succeeded is recorded; one
     * still running, or over without moving the VM, is stopped and cleaned up
     * by StopMoveMigration in the queue, as at the move's deadline. The task
     * keeps its copy's UPID until then, so it cannot be marked failed yet.
     */
    public function checkBeforeAbandoning(Task $task): void
    {
        $move = $task->move;
        $upid = $task->stageValue('upid');

        if ($move === null || $move->migrated_at !== null || ! is_string($upid)) {
            return;
        }

        try {
            if ($this->source($move)->taskWaiter()->check(Upid::parse($upid))) {
                $this->copied($task, $move);

                return;
            }
        } catch (ProxmoxUnreachable) {
            // Whether the copy finished is not known: try again later.
            return;
        } catch (ProxmoxException) {
            // Failed or stopped: the job sees whether it is over.
        }

        StopMoveMigration::dispatch($task->id);
    }

    /** Proxmox copied the VM: *Finish the move* continues from here. */
    private function copied(Task $task, ServerMove $move): void
    {
        $move->forceFill(['migrated_at' => now()])->save();
        $task->rememberForStage(['upid' => null, 'upid_deadline' => null]);
        $task->completeStep('migrate', "VM {$move->target_vmid} on {$move->targetNode->name} ({$move->targetCluster->name}).");
    }

    private function startMigration(ServerMove $move): Upid
    {
        $qemu = $this->source($move)->qemu($move->sourceNode->name);
        $online = $move->was_running === true && $move->kind !== ServerMoveKind::Location;
        $bwlimit = PanelSettings::get('move_bwlimit_kib');
        $bwlimit = is_int($bwlimit) ? $bwlimit : null;
        $storage = $move->targetStorage ?? throw new RuntimeException('The target storage of the move is missing.');

        if ($move->kind === ServerMoveKind::Node) {
            // A disk on shared storage the target node has too stays where it is.
            $keeps = $storage->is_shared && $storage->name === $move->sourceStorage?->name;

            return $qemu->migrate($move->source_vmid, $move->targetNode->name, $online, $keeps ? null : $storage->name, withLocalDisks: ! $keeps, bwlimitKib: $bwlimit);
        }

        // Checked again right before the copy: the shutdown may have taken minutes.
        if (! $this->target($move)->cluster()->isVmidFree($move->target_vmid)) {
            throw new ProvisioningException('VMID :vmid is no longer free on the target cluster. Start the move again.', ['vmid' => (string) $move->target_vmid]);
        }

        $cluster = $move->targetCluster;
        $endpoint = new RemoteEndpoint(
            host: $move->targetNode->apiHost() ?? throw new RuntimeException('The address of the target node is not known.'),
            port: $cluster->port,
            tokenId: (string) $cluster->incoming_token_id,
            tokenSecret: (string) $cluster->incoming_token_secret,
            fingerprint: $this->fingerprints->for($cluster, $move->targetNode, $this->target($move)),
        );

        return $qemu->remoteMigrate(
            vmid: $move->source_vmid,
            endpoint: $endpoint,
            targetVmid: $move->target_vmid,
            targetStorage: $storage->name,
            targetBridge: $this->targetBridge($move),
            online: $online,
            // A kept source copy stays locked, and only root can unlock or delete it (docs/adr/0037 §7).
            delete: true,
            bwlimitKib: $bwlimit,
        );
    }

    /**
     * The bridge net0 goes to: the same one within the location, the new
     * primary pool's in another location.
     */
    private function targetBridge(ServerMove $move): string
    {
        if ($move->kind !== ServerMoveKind::Location && count((new NetworkCards)->cards($move->server)) > 1) {
            return '1'; // Proxmox's identity bridge mapping.
        }

        $address = $move->kind === ServerMoveKind::Location
            ? $move->reservedAddresses()->with('pool')->first()
            : $move->server->ipAddresses()->with('pool')->first();

        return $address?->pool->bridge ?? 'vmbr0';
    }

    private function startAgain(ProxmoxClient $client, ServerMove $move): void
    {
        try {
            $qemu = $client->qemu($move->sourceNode->name);

            if ($qemu->config($move->source_vmid) !== null && $qemu->status($move->source_vmid)['status'] !== 'running') {
                $client->taskWaiter()->wait($qemu->power($move->source_vmid, 'start'), timeoutSeconds: 120);
            }
        } catch (ProxmoxException $e) {
            report($e);
        }
    }

    /**
     * The server is where Proxmox put it: its cluster, node, storage, VMID
     * and, for another location, its location and the addresses the move
     * held (the old ones are released).
     *
     * @throws ProxmoxException
     */
    private function record(Task $task, ServerMove $move): null
    {
        if ($move->recorded_at !== null) {
            return null;
        }

        $server = $move->server;

        if ($move->kind === ServerMoveKind::Node) {
            $node = collect($this->source($move)->cluster()->guests())->firstWhere('vmid', $move->source_vmid)?->node;

            if ($node !== $move->targetNode->name) {
                throw new ProvisioningException('Proxmox reports the VM on :node instead of :target.', ['node' => (string) $node, 'target' => $move->targetNode->name]);
            }
        }

        Cache::lock("provisioning:location:{$move->target_location_id}", 30)->block(15, function () use ($move, $server) {
            DB::transaction(function () use ($move, $server) {
                $server->forceFill([
                    'location_id' => $move->target_location_id,
                    'cluster_id' => $move->target_cluster_id,
                    'node_id' => $move->target_node_id,
                    'storage_id' => $move->target_storage_id,
                    'vmid' => $move->target_vmid,
                    // Looked at again on the next sync of its new cluster.
                    'firewall_checked_at' => null,
                    // Left on the old node, VMID or cluster, where another VM may use the names now.
                    'stale_volumes' => null,
                ])->save();

                if ($move->kind === ServerMoveKind::Location) {
                    $this->ips->switchToMoveAddresses($move, $server);
                }

                $move->forceFill(['recorded_at' => now()])->save();
            });
        });

        $task->setRelation('server', $server->refresh());
        $task->completeStep('record');

        return null;
    }

    /**
     * Remote migration puts the VM into no pool: the incoming move token adds
     * it to the target's resource pool, where the panel's token reaches it.
     */
    private function adopt(Task $task, ServerMove $move): null
    {
        $pool = $move->targetCluster->resource_pool;
        $connection = $move->targetCluster->incomingConnection();

        if ($pool !== null && $connection !== null) {
            try {
                $this->clients->make($connection)->pools()->addVm($pool, $move->target_vmid);
            } catch (ProxmoxException $e) {
                // A retry (*Finish the move*) finds it in the pool already, and the narrow
                // incoming token may not read the pool: the cluster's own token can.
                if (! in_array($move->target_vmid, $this->target($move)->pools()->members($pool), true)) {
                    throw $e;
                }
            }
        }

        $task->completeStep('adopt', $pool === null ? null : "Resource pool {$pool}.");

        return null;
    }

    /**
     * After a move to another location: net0 on the new pool's bridge and
     * VLAN, its nameservers, and the VM's notes and tags with the new
     * addresses. ipconfig0 stays (docs/adr/0011); the address script applies
     * the new addresses inside the guest.
     */
    private function configure(Task $task, ServerMove $move): null
    {
        $server = $this->server($move);
        $qemu = $this->target($move)->qemu($move->targetNode->name);
        $current = $qemu->config($server->vmid) ?? [];
        $params = $this->network->proxmoxParams($server, is_string($current['net0'] ?? null) ? $current['net0'] : null);

        $this->network->applyCards($server, $qemu, replaceAll: true);
        $qemu->updateConfig($server->vmid, array_filter([
            'nameserver' => $params['nameserver'] ?? null,
            'description' => VmLabels::description($server),
        ], fn ($value) => $value !== null));

        // A new address with a provider-issued MAC changes the VM's MAC: ownership checks
        // and the anti-spoofing link-local address written next go by the recorded one.
        $mac = $this->network->macAddress($qemu->config($server->vmid) ?? []);

        if ($mac !== null && $server->mac_address !== $mac) {
            $server->forceFill(['mac_address' => $mac])->save();
        }

        $task->completeStep('configure_network', VmLabels::applyTags($qemu, $server));

        return null;
    }

    /**
     * The VM firewall came along as it was: anti-spoofing, the panel's rules
     * and IP sets are written again for the target (protected networks of
     * the new nodes, new addresses), then read back.
     *
     * @throws ProxmoxException
     */
    private function writeFirewall(Task $task, ServerMove $move): null
    {
        $server = $this->server($move);
        $qemu = $this->target($move)->qemu($move->targetNode->name);

        $this->network->applyAntiSpoofing($server, $qemu);
        foreach ((new NetworkCards)->cards($server) as $index => $card) {
            $qemu->enableInterfaceFirewall($server->vmid, $index);
        }
        $this->firewallRules->apply($qemu, $server, always: true);
        $this->firewall->recheck($server, $qemu);
        $task->completeStep('firewall');

        return null;
    }

    private function start(Task $task, ServerMove $move): ?int
    {
        $client = $this->target($move);
        $qemu = $client->qemu($move->targetNode->name);

        $delay = $this->stages->proxmoxTask(
            $task,
            $client,
            fn () => $qemu->status($move->target_vmid)['status'] !== 'running' ? $qemu->power($move->target_vmid, 'start') : null,
            timeoutSeconds: 300,
        );

        if ($delay === null) {
            $task->completeStep('start');
        }

        return $delay;
    }

    private function waitForAgent(Task $task, ServerMove $move): ?int
    {
        $state = $task->stage_state ?? [];
        $delay = $this->guestScripts->checkReady($task, $this->server($move), $state);
        $task->rememberForStage($state);

        return $delay;
    }

    /**
     * The new primary, default route and additional addresses inside the
     * guest. A stopped server gets them with Apply again once it runs.
     */
    private function applyAddresses(Task $task, ServerMove $move): null
    {
        if ($move->was_running !== true) {
            $task->completeStep(GuestScriptEvent::AddressesChanged->step(), 'The server is stopped: start it, then use Apply again under IP addresses.');

            return null;
        }

        $this->guestScripts->run($task, $this->server($move), GuestScriptEvent::AddressesChanged);

        return null;
    }

    private function verify(Task $task, ServerMove $move): null
    {
        $this->verifier->verifyStep($task, $this->server($move));

        return null;
    }

    private function finish(Task $task, ServerMove $move): null
    {
        $move->forceFill(['status' => ServerMoveStatus::Succeeded, 'error' => null, 'finished_at' => now()])->save();
        AuditLog::record('server.moved', $move->user, $move->server, $this->mover->auditProperties($move));

        return null;
    }

    private function source(ServerMove $move): ProxmoxClient
    {
        return $this->clients->forCluster($move->sourceCluster);
    }

    private function target(ServerMove $move): ProxmoxClient
    {
        return $this->clients->forCluster($move->targetCluster);
    }

    /**
     * The server as it is now, with its relations at the target.
     */
    private function server(ServerMove $move): Server
    {
        return $move->server->refresh();
    }
}

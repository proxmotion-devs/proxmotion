<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Enums\ServerStatus;
use App\Enums\TaskType;
use App\Models\Server;
use App\Models\Task;
use App\Provisioning\Network\LxcBootGuard;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\Network\ServerFirewall;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\Stages\StageRunner;
use App\Proxmox\Data\Upid;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\Resources\LxcResource;
use App\Proxmox\Resources\QemuResource;
use RuntimeException;

final readonly class CreateContainerPipeline implements StagedPipeline
{
    public const STEPS = ['create_container', 'firewall', 'start'];

    public function __construct(
        private ProxmoxClientFactory $clients,
        private StageRunner $stages,
        private NetworkConfig $network,
        private ServerFirewall $firewall,
        private LxcBootGuard $bootGuard,
    ) {}

    public function stages(): array
    {
        return [...self::STEPS, 'finish'];
    }

    public function runStage(Task $task, string $stage): ?int
    {
        $server = $task->server;
        $client = $this->clients->forCluster($server->cluster);
        $container = $client->lxc($server->node->name);

        $delay = match ($stage) {
            'create_container' => $this->createContainerStage($task, $server, $client, $container),
            'firewall' => $this->firewallStage($server, $container),
            'start' => $this->startStage($task, $server, $client, $container),
            'finish' => $this->finishStage($task, $server, $container),
            default => throw new RuntimeException("Unknown LXC provisioning stage: {$stage}"),
        };

        if ($delay !== null || $stage === 'finish') {
            return $delay;
        }

        $task->completeStep($stage);

        return null;
    }

    private function createContainerStage(Task $task, Server $server, ProxmoxClient $client, LxcResource $container): ?int
    {
        if (! $server->node->lxc_provisioning_enabled || $server->node->is_maintenance
            || ($server->cluster->guestFirewallProblem() !== null && ! $this->firewallReady($client))) {
            throw new RuntimeException('This node is unavailable for LXC provisioning.');
        }

        if ($task->type === TaskType::Create) {
            $server->forceFill(['status' => ServerStatus::Provisioning])->save();
        }

        try {
            $delay = $this->stages->proxmoxTask($task, $client, function () use ($task, $server, $container): ?Upid {
                // Each attempt is one try of StageRunner's storage lock retries: a create that failed
                // on the lock (or whose worker never started) changed nothing and is sent again.
                $attempt = $task->stageValue('lock_retries');
                $attempt = is_int($attempt) ? $attempt : 0;
                $submitted = $task->stageValue('submitted');
                // `true` from a run before attempts were counted: the first attempt.
                $submitted = $submitted === true ? 0 : $submitted;

                if (self::ownedConfig($container, $server) !== null || $submitted === $attempt) {
                    return null;
                }

                // Persist intent before POST. A lost response is reconciled by reading configuration.
                $task->rememberForStage(['submitted' => $attempt]);

                try {
                    return $this->create($container, $server, $task);
                } catch (ProxmoxUnreachable $e) {
                    // Never sent: the next run must send it, not wait for a container that never comes.
                    if (! $e->maybeSent) {
                        $task->rememberForStage(['submitted' => null]);
                    }

                    throw $e;
                }
            }, timeoutSeconds: 600);
        } catch (ProxmoxUnreachable) {
            return 5;
        }

        if ($delay !== null) {
            return $delay;
        }

        try {
            $config = self::ownedConfig($container, $server);
        } catch (ProxmoxUnreachable) {
            return 5;
        }

        if ($config === null || isset($config['lock'])) {
            return 5;
        }

        $mac = $this->network->macAddress($config);

        if ($mac !== null && $server->mac_address !== $mac) {
            $server->forceFill(['mac_address' => $mac])->save();
        }

        return null;
    }

    /**
     * The datacenter firewall as Proxmox reports it now: the stored state is
     * from the last sync, and a reinstall checked it live before deleting the
     * container.
     */
    private function firewallReady(ProxmoxClient $client): bool
    {
        try {
            $firewall = $client->cluster()->firewall();
        } catch (ProxmoxUnreachable) {
            return false;
        }

        return $firewall->enabled && $firewall->ebtables;
    }

    private function firewallStage(Server $server, LxcResource $container): null
    {
        $config = self::ownedConfig($container, $server) ?? throw new RuntimeException('The LXC container is missing.');

        if (! QemuResource::interfaceFirewalled((string) ($config['net0'] ?? ''))) {
            throw new RuntimeException('The LXC network interface firewall is disabled.');
        }

        $allowed = $this->network->antiSpoofingAddresses($server);
        // A VM moved away from this cluster under the same VMID may have left its firewall file.
        $container->removeLeftoverFirewall($server->vmid);
        $container->enableAntiSpoofing($server->vmid, $allowed);
        $container->pruneAntiSpoofing($server->vmid, $allowed);
        $this->firewall->apply($container, $server);

        return null;
    }

    private function startStage(Task $task, Server $server, ProxmoxClient $client, LxcResource $container): ?int
    {
        $config = self::ownedConfig($container, $server) ?? throw new RuntimeException('The LXC container is missing.');
        $this->bootGuard->check($client, $container, $server, $config);

        return $this->stages->proxmoxTask(
            $task,
            $client,
            fn () => ($container->status($server->vmid)['status'] ?? null) === 'running' ? null : $container->power($server->vmid, 'start'),
            timeoutSeconds: 300,
        );
    }

    private function finishStage(Task $task, Server $server, LxcResource $container): null
    {
        $config = self::ownedConfig($container, $server) ?? throw new RuntimeException('The LXC container is missing.');

        if (($container->status($server->vmid)['status'] ?? null) !== 'running') {
            throw new RuntimeException('The LXC container is not running.');
        }

        $server->forceFill([
            'status' => ServerStatus::Active,
            'provisioned_at' => $task->type === TaskType::Create ? ($server->provisioned_at ?? now()) : $server->provisioned_at,
            'lxc_archive' => self::archive($server, $task),
            'mac_address' => $this->network->macAddress($config) ?? $server->mac_address,
            ...($task->secret === null ? [] : ['root_password' => $task->secret]),
        ])->save();

        return null;
    }

    private function create(LxcResource $container, Server $server, Task $task): Upid
    {
        $preservedNet0 = $task->type === TaskType::Reinstall && $server->mac_address !== null
            ? "virtio={$server->mac_address}"
            : null;
        $network = $this->network->proxmoxParams($server, $preservedNet0);
        $net0 = explode(',', $network['net0'] ?? '');
        $model = array_shift($net0);
        $ip = $network['ipconfig0'] ?? throw new RuntimeException('The LXC container needs a reserved IPv4 address.');
        if (str_starts_with($model, 'virtio=')) {
            $net0[] = 'hwaddr='.substr((string) $model, 7);
        }

        $password = $task->secret ?? $server->root_password;
        $storage = $server->storage()->first() ?? throw new RuntimeException('The LXC storage is missing.');

        return $container->create([
            'vmid' => $server->vmid,
            'ostemplate' => self::archive($server, $task) ?? throw new RuntimeException('The LXC archive is missing.'),
            'rootfs' => $storage->name.':'.intdiv($server->disk_mib, 1024),
            'hostname' => $server->hostname,
            'cores' => $server->cpu_cores,
            'memory' => $server->memory_mib,
            'net0' => implode(',', ['name=eth0', ...$net0, $ip]),
            'description' => self::description($server, $task),
            ...($server->cluster->resource_pool === null ? [] : ['pool' => $server->cluster->resource_pool]),
            ...(isset($network['nameserver']) ? ['nameserver' => $network['nameserver']] : []),
            ...($password === null ? [] : ['password' => $password]),
            ...($server->ssh_keys === null || $server->ssh_keys === '' ? [] : ['ssh-public-keys' => $server->ssh_keys]),
        ]);
    }

    /** @return array<string, mixed>|null */
    public static function ownedConfig(LxcResource $container, Server $server): ?array
    {
        $config = $container->config($server->vmid);
        $description = trim((string) ($config['description'] ?? ''));
        if ($config !== null && ! $server->matchesLxcDescription($description)) {
            throw new RuntimeException('The LXC container ownership could not be verified.');
        }

        return $config;
    }

    public static function description(Server $server, Task $task): string
    {
        $operation = $task->input['lxc_reinstall'] ?? null;

        return $server->lxcOwnershipMarker().(is_string($operation) ? "\nReinstall ".$operation : '');
    }

    public static function archive(Server $server, Task $task): ?string
    {
        $target = $task->input['lxc_archive'] ?? null;

        return $task->type === TaskType::Reinstall && is_string($target) ? $target : $server->lxc_archive;
    }
}

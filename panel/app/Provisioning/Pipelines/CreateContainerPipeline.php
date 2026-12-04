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
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\Resources\LxcResource;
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

        if ($stage === 'create_container') {
            if (! $server->node->lxc_provisioning_enabled || $server->node->is_maintenance
                || $server->cluster->guestFirewallProblem() !== null) {
                throw new RuntimeException('This node is unavailable for LXC provisioning.');
            }

            if ($task->type === TaskType::Create) {
                $server->forceFill(['status' => ServerStatus::Provisioning])->save();
            }
            try {
                $delay = $this->stages->proxmoxTask($task, $client, function () use ($task, $server, $container): ?Upid {
                    if (self::ownedConfig($container, $server) !== null || $task->stageValue('submitted') === true) {
                        return null;
                    }

                    // Persist intent before POST. A lost response is reconciled by reading configuration.
                    $task->rememberForStage(['submitted' => true]);

                    return $this->create($container, $server, $task);
                }, timeoutSeconds: 600);
            } catch (ProxmoxUnreachable) {
                return 5;
            }

            if ($delay !== null) {
                return $delay;
            }

            $config = self::ownedConfig($container, $server);
            if ($config === null || isset($config['lock'])) {
                return 5;
            }
        } else {
            $config = self::ownedConfig($container, $server) ?? throw new RuntimeException('The LXC container is missing.');
            if ($stage === 'firewall') {
                if (! in_array('firewall=1', explode(',', (string) ($config['net0'] ?? '')), true)) {
                    throw new RuntimeException('The LXC network interface firewall is disabled.');
                }

                $container->enableAntiSpoofing($server->vmid, $this->network->allowedAddresses($server));
                $this->firewall->apply($container, $server);
            } elseif ($stage === 'start') {
                $this->bootGuard->check($client, $container, $server, $config);

                $delay = $this->stages->proxmoxTask(
                    $task,
                    $client,
                    fn () => ($container->status($server->vmid)['status'] ?? null) === 'running' ? null : $container->power($server->vmid, 'start'),
                    timeoutSeconds: 300,
                );
                if ($delay !== null) {
                    return $delay;
                }
            } elseif ($stage === 'finish') {
                if (($container->status($server->vmid)['status'] ?? null) !== 'running') {
                    throw new RuntimeException('The LXC container is not running.');
                }

                $server->forceFill([
                    'status' => ServerStatus::Active,
                    'provisioned_at' => now(),
                    'lxc_archive' => self::archive($server, $task),
                    ...($task->secret === null ? [] : ['root_password' => $task->secret]),
                ])->save();

                return null;
            }
        }

        $task->completeStep($stage);

        return null;
    }

    private function create(LxcResource $container, Server $server, Task $task): Upid
    {
        $network = $this->network->proxmoxParams($server);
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

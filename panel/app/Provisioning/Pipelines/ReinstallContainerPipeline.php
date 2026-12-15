<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Models\Task;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\Stages\StageRunner;
use App\Proxmox\ProxmoxClientFactory;

final readonly class ReinstallContainerPipeline implements StagedPipeline
{
    public const STEPS = ['stop', 'destroy', ...CreateContainerPipeline::STEPS];

    public function __construct(
        private CreateContainerPipeline $build,
        private ProxmoxClientFactory $clients,
        private StageRunner $stages,
    ) {}

    public function stages(): array
    {
        return ['stop', 'destroy', ...$this->build->stages()];
    }

    public function runStage(Task $task, string $stage): ?int
    {
        if (! in_array($stage, ['stop', 'destroy'], true)) {
            return $this->build->runStage($task, $stage);
        }

        $server = $task->server;
        $client = $this->clients->forCluster($server->cluster);
        $container = $client->lxc($server->node->name);
        // A stop already sent and finished is only waited for: sending it again would start over.
        $stopped = $stage === 'stop' && $task->stageValue('stopping') === true && ! is_string($task->stageValue('upid'));
        $delay = $stopped ? null : $this->stages->proxmoxTask($task, $client, function () use ($task, $stage, $server, $client, $container) {
            $config = CreateContainerPipeline::ownedConfig($container, $server);
            if ($config === null) {
                if (! $client->cluster()->isVmidFree($server->vmid)) {
                    throw new ProvisioningException('The LXC VMID is still in use. Check the container location before reinstalling.');
                }
            }
            if ($config !== null && trim(str_replace("\r\n", "\n", (string) ($config['description'] ?? ''))) === CreateContainerPipeline::description($server, $task)) {
                return null;
            }
            if (isset($config['lock'])) {
                throw new ProvisioningException('The LXC container is locked by another Proxmox operation.');
            }

            $archive = CreateContainerPipeline::archive($server, $task);
            $storage = $server->storage;
            $firewall = $client->cluster()->firewall();
            if ($archive === null || $storage === null || ! $storage->is_available || ! in_array('rootdir', $storage->content, true)
                || ! $server->node->lxc_provisioning_enabled || $server->node->is_maintenance
                || ! $firewall->enabled || ! $firewall->ebtables
                || ! $client->nodes()->hasContainerArchive($server->node->name, $archive)) {
                throw new ProvisioningException('The LXC archive, target storage or firewall is unavailable for reinstall.');
            }

            if ($config === null) {
                return null;
            }

            $running = ($container->status($server->vmid)['status'] ?? null) === 'running';
            if ($stage === 'stop') {
                if (! $running) {
                    return null;
                }

                $upid = $container->power($server->vmid, 'stop');
                $task->rememberForStage(['stopping' => true]);

                return $upid;
            }
            if ($running) {
                throw new ProvisioningException('The LXC container is still running.');
            }

            return $container->destroy($server->vmid);
        }, timeoutSeconds: 600);

        // The stop task can end a moment before Proxmox reports the container
        // stopped; the destroy refuses a running one.
        if ($delay === null && $stage === 'stop' && $task->stageValue('stopping') === true) {
            $delay = $this->stages->until($task, fn () => ($container->status($server->vmid)['status'] ?? null) !== 'running', 60, 'The LXC container was still running :seconds seconds after it was stopped.');
        }

        if ($delay === null) {
            $task->completeStep($stage);
        }

        return $delay;
    }
}

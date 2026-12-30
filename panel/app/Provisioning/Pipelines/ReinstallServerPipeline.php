<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Domain\Apps\AppInstallations;
use App\Domain\Apps\AppStarter;
use App\Domain\Servers\ServerReinstaller;
use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\Task;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\StaleVolumes;

/**
 * Stop → delete the VM and its disks → build it again from the chosen OS
 * template with the same VMID, IP addresses and MAC address → wait for the
 * guest agent (ADR 0004). The server's OS template, root password and SSH
 * keys were already updated when the reinstall was requested.
 *
 * Runs in stages like creating a server (docs/adr/0032), sharing its build
 * stages. Re-running after a failure is safe. If the old VM was already
 * deleted by a previous attempt, its MAC address is gone and the new VM gets
 * a new one.
 */
final readonly class ReinstallServerPipeline implements StagedPipeline
{
    public function __construct(
        private CreateServerPipeline $create,
        private AppInstallations $apps,
        private AppStarter $appStarter,
    ) {}

    public function stages(): array
    {
        return ['prepare', 'destroy', ...CreateServerPipeline::BUILD_STAGES, 'finish'];
    }

    public function runStage(Task $task, string $stage): ?int
    {
        $server = $task->server;

        return match ($stage) {
            'prepare' => $this->prepare($task, $server),
            'destroy' => $this->destroy($task, $server),
            'finish' => $this->finish($task, $server),
            default => $this->create->runBuildStage($task, $stage),
        };
    }

    private function prepare(Task $task, Server $server): ?int
    {
        $server->forceFill(['status' => ServerStatus::Reinstalling])->save();

        // Before anything is stopped: the template may have gone since the reinstall was asked for.
        $osTemplate = $server->osTemplate()->first() ?? throw ProvisioningException::noTemplate();

        if (! $osTemplate->clonableOnto($server)) {
            throw new ProvisioningException(ServerReinstaller::REMOTE_TEMPLATE);
        }

        return $this->create->stopOldVm($task, $server);
    }

    private function destroy(Task $task, Server $server): ?int
    {
        $delay = $this->create->destroyOldVm($task, $server);

        if ($delay === null) {
            $this->apps->serverWiped($server, 'The server was reinstalled.', keepOrdered: true);
            // Proxmox deleted the VM's old copies with it, and the new VM reuses their names.
            StaleVolumes::drop($server);
        }

        return $delay;
    }

    private function finish(Task $task, Server $server): null
    {
        $task->rememberInput('previous_net0', null);
        $server->forceFill(['status' => ServerStatus::Active, 'root_password_unrevealed' => true])->save();

        // The app chosen with the new system (ADR 0004): never fails the reinstall.
        $this->appStarter->startOrdered($task, $server);

        return null;
    }
}

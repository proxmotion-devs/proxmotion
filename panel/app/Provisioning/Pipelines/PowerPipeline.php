<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Domain\Servers\GuestScripts;
use App\Domain\Settings\PanelSettings;
use App\Enums\GuestType;
use App\Enums\PowerAction;
use App\Enums\ServerStatus;
use App\Enums\SuspendMode;
use App\Enums\SuspensionCause;
use App\Models\Server;
use App\Models\Task;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\GuestRefresh;
use App\Provisioning\Network\LxcBootGuard;
use App\Provisioning\StaleVolumes;
use App\Proxmox\Exceptions\ProxmoxTaskFailed;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\Resources\LxcResource;
use App\Proxmox\Resources\QemuResource;
use App\Proxmox\TaskWaiter;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/**
 * Suspending shuts the VM down (from inside, the power cut after the shutdown
 * timeout of Panel settings) or pauses it with its memory kept, as Panel
 * settings choose (docs/adr/0058); unsuspending starts or resumes it again and
 * waits for its guest agent. Disks and IPs are kept.
 *
 * Power actions (start, shutdown, stop, reboot) change only the VM's power
 * state, never the server's status. They do nothing when the VM is already in
 * the requested state, so re-running them is safe. A shutdown asks the guest
 * first and cuts the power once the shutdown timeout has passed.
 */
final readonly class PowerPipeline
{
    /** How long a rebooted VM may take to start again after its shutdown. */
    private const REBOOT_START_SECONDS = 60;

    /** How long an unsuspended server's guest agent may take to answer before it counts as active anyway. */
    private const UNSUSPEND_AGENT_SECONDS = 180;

    public function __construct(
        private ProxmoxClientFactory $clients,
        private GuestScripts $guestScripts,
        private GuestRefresh $refresh,
        private StaleVolumes $staleVolumes,
        private LxcBootGuard $lxcBootGuard,
    ) {}

    public function power(Task $task, PowerAction $action): void
    {
        $server = $task->server;
        $client = $this->clients->forCluster($server->cluster);
        if ($server->guest_type === GuestType::Lxc) {
            $container = $client->lxc($server->node->name);
            $waiter = $client->taskWaiter();
            $waiter->waitForVm($server->node->name, $server->vmid);
            $config = CreateContainerPipeline::ownedConfig($container, $server)
                ?? throw new \RuntimeException('The LXC container is missing.');

            $running = ($container->status($server->vmid)['status'] ?? null) === 'running';
            $command = match ($action) {
                PowerAction::Start => $running ? null : 'start',
                PowerAction::Stop, PowerAction::Shutdown => $running ? $action->value : null,
                PowerAction::Reboot => $running ? 'reboot' : 'start',
            };
            if ($command !== null) {
                if ($command === 'start' || $command === 'reboot') {
                    $this->lxcBootGuard->check($client, $container, $server, $config);
                }

                $timeout = self::shutdownTimeout();
                $client->taskWaiter()->wait(
                    $container->power($server->vmid, $command, $command === 'shutdown' ? $timeout : null),
                    timeoutSeconds: max(300, $timeout + 60),
                );
            }
            $task->completeStep($action->value);

            return;
        }

        $qemu = $client->qemu($server->node->name);
        $waiter = $client->taskWaiter();
        $waiter->waitForVm($server->node->name, $server->vmid);

        $status = $qemu->status($server->vmid);
        $running = $status['status'] === 'running';

        if ($action === PowerAction::Start && $running && $status['paused']) {
            // Paused outside a suspension (e.g. by hand on Proxmox): starting means carrying on.
            $waiter->wait($qemu->power($server->vmid, 'resume'), timeoutSeconds: 120);
        } elseif ($action === PowerAction::Start && ! $running) {
            $waiter->wait($qemu->power($server->vmid, 'start'), timeoutSeconds: 300);

            if (! $this->waitForState($qemu, $server->vmid, true, self::REBOOT_START_SECONDS)) {
                $task->completeStep($action->value, 'The server had not started '.self::REBOOT_START_SECONDS.' seconds after the start task.');

                return;
            }
        } elseif ($action === PowerAction::Shutdown && $running) {
            $this->shutDown($waiter, $qemu, $server->vmid);
        } elseif ($action === PowerAction::Stop && $running) {
            $waiter->wait($qemu->power($server->vmid, 'stop'), timeoutSeconds: 120);
            $this->stopped($qemu, $server->vmid, 120);
        } elseif ($action === PowerAction::Reboot) {
            // Rebooting a stopped VM starts it.
            $started = Carbon::now();
            $timeout = self::shutdownTimeout();
            $forced = false;

            try {
                $waiter->wait($qemu->power($server->vmid, $running ? 'reboot' : 'start', timeout: $timeout), timeoutSeconds: max(300, $timeout + 60));
            } catch (ProxmoxTaskFailed $failed) {
                // A guest that ignores the request (e.g. one still booting) is cut off like a shutdown is
                // (docs/adr/0058); never for another failure, such as a VM locked by a backup.
                if (! $running || ! str_contains($failed->getMessage(), 'got timeout') || $qemu->status($server->vmid)['status'] !== 'running') {
                    throw $failed;
                }

                $waiter->wait($qemu->power($server->vmid, 'stop'), timeoutSeconds: 120);
                $this->stopped($qemu, $server->vmid, 120);
                $waiter->wait($qemu->power($server->vmid, 'start'), timeoutSeconds: 300);
                $forced = true;
            }

            $back = $running && ! $forced
                ? $this->waitForRestart($qemu, $server->vmid, $status, $started, self::REBOOT_START_SECONDS)
                : $this->waitForState($qemu, $server->vmid, true, self::REBOOT_START_SECONDS);

            if (! $back) {
                $task->completeStep($action->value, 'The server was shut down but had not started again after '.self::REBOOT_START_SECONDS.' seconds.');

                return;
            }

            if ($forced) {
                $task->completeStep($action->value, 'The guest did not shut down within '.$timeout.' seconds, so it was stopped and started again.');
            }
        }

        if (! ($forced ?? false)) {
            $task->completeStep($action->value);
        }

        if ($action === PowerAction::Start || $action === PowerAction::Reboot) {
            $this->clearRebootRequired($server, $qemu);
            // Only a new QEMU process frees old disk copies of a disk move: a Start of a VM
            // that already ran (or was paused) keeps the process that may still hold them.
            if ($action === PowerAction::Reboot || ! $running) {
                $this->staleVolumes->clean($server);
            }
            $this->refreshGuest($task, $server);
        }
    }

    /**
     * A server rolled back to a snapshot gets its addresses, hostname and
     * SSH keys back at its first start through the panel (docs/adr/0051 §5).
     */
    private function refreshGuest(Task $task, Server $server): void
    {
        if ($server->refresh()->guest_refresh_pending) {
            $this->refresh->run($task, $server);
        }
    }

    /**
     * A (re)start applies changes Proxmox kept pending (ChangeResourcesPipeline).
     */
    private function clearRebootRequired(Server $server, QemuResource $qemu): void
    {
        if ($server->reboot_required && $qemu->pendingChanges($server->vmid) === []) {
            $server->forceFill(['reboot_required' => false])->save();
        }
    }

    /**
     * The reboot task ends once the guest has shut down; Proxmox starts it
     * again a few seconds later (qmeventd, seen on PVE 9.2.2). For a VM
     * Proxmox HA manages, start, stop and shutdown tasks only ask the HA
     * manager, which acts 10 to 15 seconds later (seen on PVE 9.3.1).
     */
    private function waitForState(QemuResource $qemu, int $vmid, bool $running, int $seconds): bool
    {
        return $this->waitFor(fn () => ($qemu->status($vmid)['status'] === 'running') === $running, $seconds);
    }

    /** @phpstan-impure asks Proxmox each time */
    private function containerRunning(LxcResource $container, int $vmid): bool
    {
        return ($container->status($vmid)['status'] ?? null) === 'running';
    }

    /**
     * Check $reached every 2 seconds for at most $seconds.
     *
     * @param  Closure(): bool  $reached
     */
    private function waitFor(Closure $reached, int $seconds): bool
    {
        $deadline = Carbon::now()->addSeconds($seconds);

        while (! $reached()) {
            if (Carbon::now()->greaterThanOrEqualTo($deadline)) {
                return false;
            }

            Sleep::for(2)->seconds();
        }

        return true;
    }

    /**
     * Wait until the VM that ran as $before runs again in a new QEMU process.
     * Running alone proves nothing: for a VM Proxmox HA manages the reboot
     * task only hands the request to the HA manager, and the VM is still the
     * old one for a few seconds. It restarted once it was seen stopped and
     * runs again, or runs in a new process (restarted()).
     *
     * @param  array{status: string, uptime: int|null, paused: bool, ha_managed: bool, pid: int|null}  $before
     */
    private function waitForRestart(QemuResource $qemu, int $vmid, array $before, Carbon $asked, int $seconds): bool
    {
        $deadline = Carbon::now()->addSeconds($seconds);
        $wasDown = false;

        while (true) {
            $now = $qemu->status($vmid);

            if ($now['status'] !== 'running') {
                $wasDown = true;
            } elseif ($wasDown || self::restarted($before, $now, (int) $asked->diffInSeconds(Carbon::now()))) {
                return true;
            }

            if (Carbon::now()->greaterThanOrEqualTo($deadline)) {
                return false;
            }

            Sleep::for(2)->seconds();
        }
    }

    /**
     * Whether the running VM $now is another QEMU process than $before,
     * $elapsed seconds after the reboot was asked for. A new process id says
     * so. Without one, the uptime: one that fell, or one that grew less than
     * the time since (Proxmox reports whole seconds, hence 2 seconds of slack;
     * a VM that did not restart has grown by at least that time). A restart
     * within those 2 seconds looks like no restart and is seen only when the
     * VM was seen stopped meanwhile.
     *
     * @param  array{status: string, uptime: int|null, paused: bool, ha_managed: bool, pid: int|null}  $before
     * @param  array{status: string, uptime: int|null, paused: bool, ha_managed: bool, pid: int|null}  $now
     */
    private static function restarted(array $before, array $now, int $elapsed): bool
    {
        if ($before['pid'] !== null && $now['pid'] !== null) {
            return $now['pid'] !== $before['pid'];
        }

        if ($before['uptime'] === null || $now['uptime'] === null) {
            return true;
        }

        return $now['uptime'] < $before['uptime'] || $now['uptime'] + 2 < $before['uptime'] + $elapsed;
    }

    public function suspend(Task $task): void
    {
        $server = $task->server;
        $client = $this->clients->forCluster($server->cluster);
        $waiter = $client->taskWaiter();
        $waiter->waitForVm($server->node->name, $server->vmid);

        if ($server->guest_type === GuestType::Lxc) {
            // Proxmox's container suspend (CRIU) is experimental: containers are always shut down.
            $container = $client->lxc($server->node->name);
            $timeout = self::shutdownTimeout();

            if ($this->containerRunning($container, $server->vmid)) {
                $waiter->wait($container->power($server->vmid, 'shutdown', $timeout), timeoutSeconds: $timeout + 60);

                // As for VMs: the task can end before Proxmox reports the container stopped.
                if (! $this->waitFor(fn () => ! $this->containerRunning($container, $server->vmid), 60)) {
                    throw new ProvisioningException('The server was still running :seconds seconds after it was stopped.', ['seconds' => '60']);
                }
            }

            $this->markSuspended($task, $server, SuspendMode::Shutdown);

            return;
        }

        $qemu = $client->qemu($server->node->name);
        $status = $qemu->status($server->vmid);
        $mode = SuspendMode::tryFrom((string) PanelSettings::get('suspend_mode')) ?? SuspendMode::Shutdown;

        if ($status['status'] === 'running') {
            if ($mode === SuspendMode::Pause) {
                if (! $status['paused']) {
                    $waiter->wait($qemu->power($server->vmid, 'suspend'), timeoutSeconds: 120);
                }
            } else {
                $this->shutDown($waiter, $qemu, $server->vmid);
            }
        } else {
            // Already off: unsuspending starts it, as after a shutdown.
            $mode = SuspendMode::Shutdown;
        }

        $this->markSuspended($task, $server, $mode);
    }

    private function markSuspended(Task $task, Server $server, SuspendMode $mode): void
    {
        $task->completeStep($mode === SuspendMode::Pause ? 'pause' : 'stop');
        $server->forceFill(['status' => ServerStatus::Suspended, 'suspend_mode' => $mode])->save();
    }

    /**
     * Ask the guest to shut down; Proxmox cuts the power once the shutdown
     * timeout of Panel settings has passed (docs/adr/0058).
     */
    private function shutDown(TaskWaiter $waiter, QemuResource $qemu, int $vmid): void
    {
        $timeout = self::shutdownTimeout();

        $waiter->wait($qemu->power($vmid, 'shutdown', forceStop: true, timeout: $timeout), timeoutSeconds: $timeout + 60);
        $this->stopped($qemu, $vmid, $timeout + 60);
    }

    /**
     * @throws ProvisioningException when the VM is still running after $seconds
     */
    private function stopped(QemuResource $qemu, int $vmid, int $seconds): void
    {
        if (! $this->waitForState($qemu, $vmid, false, $seconds)) {
            throw new ProvisioningException('The server was still running :seconds seconds after it was stopped.', ['seconds' => (string) $seconds]);
        }
    }

    /**
     * Active again, unless the panel's own unsuspend at the end of a traffic period
     * lost its suspension meanwhile: checked under the server's lock, as a billing
     * system or administrator takes a suspension over under it.
     *
     * @throws ProvisioningException when the suspension is no longer the panel's
     */
    private function markUnsuspended(Task $task, Server $server): void
    {
        $periodEnded = (($task->input ?? [])['traffic_period_ended'] ?? false) === true;

        DB::transaction(function () use ($server, $periodEnded): void {
            $current = Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();

            if ($periodEnded && $current->suspension_cause !== SuspensionCause::Traffic) {
                throw new ProvisioningException('The server is no longer suspended over its traffic quota.');
            }

            $server->forceFill(['status' => ServerStatus::Active, 'suspension_reason' => null, 'suspension_cause' => null, 'suspend_mode' => null])->save();
        });
    }

    public static function shutdownTimeout(): int
    {
        return max(10, (int) PanelSettings::get('shutdown_timeout_seconds'));
    }

    public function unsuspend(Task $task): void
    {
        $server = $task->server;

        // The panel queues an unsuspend of its own when a traffic period ends
        // (docs/adr/0039); a billing system that suspended the server before the
        // task ran took the suspension over, and it stays suspended.
        if ((($task->input ?? [])['traffic_period_ended'] ?? false) === true && $server->refresh()->suspension_cause !== SuspensionCause::Traffic) {
            throw new ProvisioningException('The server is no longer suspended over its traffic quota.');
        }
        $client = $this->clients->forCluster($server->cluster);
        $client->taskWaiter()->waitForVm($server->node->name, $server->vmid);

        if ($server->guest_type === GuestType::Lxc) {
            $container = $client->lxc($server->node->name);

            if (($container->status($server->vmid)['status'] ?? null) !== 'running') {
                $config = CreateContainerPipeline::ownedConfig($container, $server)
                    ?? throw new \RuntimeException('The LXC container is missing.');
                $this->lxcBootGuard->check($client, $container, $server, $config);
                $client->taskWaiter()->wait($container->power($server->vmid, 'start'), timeoutSeconds: 300);
            }

            $task->completeStep('start');
            $this->markUnsuspended($task, $server);

            return;
        }

        $qemu = $client->qemu($server->node->name);
        $status = $qemu->status($server->vmid);

        // Whatever the server was suspended with, its VM decides: a paused one resumes, a stopped one starts.
        $step = 'start';

        if ($status['status'] === 'running' && $status['paused']) {
            $client->taskWaiter()->wait($qemu->power($server->vmid, 'resume'), timeoutSeconds: 120);
            $step = 'resume';
        } elseif ($status['status'] !== 'running') {
            $client->taskWaiter()->wait($qemu->power($server->vmid, 'start'), timeoutSeconds: 300);
        }

        $task->completeStep($step);
        $this->guestScripts->waitForAgentStep($task, $server, self::UNSUSPEND_AGENT_SECONDS);
        $this->markUnsuspended($task, $server);
        $this->clearRebootRequired($server, $qemu);

        // Started (not resumed): a new QEMU process, so old disk copies of a disk move are free now.
        if ($step === 'start' && $status['status'] !== 'running') {
            $this->staleVolumes->clean($server);
        }

        $this->refreshGuest($task, $server);
    }
}

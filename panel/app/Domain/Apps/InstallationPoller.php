<?php

declare(strict_types=1);

namespace App\Domain\Apps;

use App\Domain\Errors\OperationErrors;
use App\Enums\AppInstallationStatus;
use App\Jobs\StopAppScript;
use App\Models\AppInstallation;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\VmOwnership;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Follows a running installer (docs/adr/0015) by reading its status.json
 * through the guest agent, and copies what the installer printed (docs/adr/0021).
 * When it reports "installed", the declared outputs are read and stored
 * encrypted; past the recipe's timeout the installation fails, also when the
 * agent stopped answering, and the installer is stopped (docs/adr/0030).
 */
final readonly class InstallationPoller
{
    /** The largest output file stored. */
    public const MAX_OUTPUT_FILE_BYTES = GuestOutputs::MAX_FILE_BYTES;

    public function __construct(
        private ProxmoxClientFactory $clients,
        private AppInstallations $installations,
        private AppLogs $logs,
    ) {}

    /**
     * One poll at a time per installation: apps:poll and an administrator
     * watching the log (docs/adr/0021) may ask at the same moment.
     */
    public function poll(AppInstallation $installation): void
    {
        Cache::lock('app-installation-poll:'.$installation->id, 120)->get(fn () => $this->pollNow($installation->refresh()));
    }

    private function pollNow(AppInstallation $installation): void
    {
        if ($installation->status !== AppInstallationStatus::Installing) {
            return;
        }

        $server = $installation->server;
        $client = $this->clients->forCluster($server->cluster);
        $agent = $client->guestAgent($server->node->name);
        $timedOut = $installation->deadline()?->isPast() ?? false;

        // Nothing is read from a VM that is not the server's: as if it did not answer.
        try {
            app(VmOwnership::class)->assertServer($client, $server);
        } catch (ForeignVm|ProxmoxException) {
            $timedOut && $this->timedOut($installation);

            return;
        }
        $directory = $installation->guestDirectory();

        try {
            // A failed runner copies the log's last line into the message, which is
            // stored, sent to billing systems and webhooks and mailed: masked like the log.
            $status = GuestOutputs::status($agent, $server->vmid, $directory);
            // A failure may name secret outputs the script reported before it failed.
            $reported = $status['state'] === 'failed' ? AppLogs::reportedSecrets($agent, $server->vmid, $directory, $installation->version->recipe()->outputs) : [];
            $status = GuestOutputs::masked($status, fn (string $text) => AppLogs::mask(AppLogs::maskForInstallation($installation, $text), $reported));
        } catch (ProxmoxException) {
            // Stopped, rebooting or the agent is down: try again next time, unless it is too late.
            $timedOut && $this->timedOut($installation);

            return;
        }

        if ($status['state'] === 'failed') {
            $log = $this->logs->current($installation);

            if ($this->settle($installation, fn () => $this->installations->failed($installation, $status['message'] ?? 'The installer failed.', $status['step']))) {
                $this->logs->finish($log);
                app(OperationErrors::class)->appInstallFailed($installation, $status['message'] ?? 'The installer failed.', $status['step']);
            }

            return;
        }

        if ($status['state'] === 'installed') {
            try {
                $outputs = GuestOutputs::read($agent, $server->vmid, $directory, $installation->version->recipe()->outputs);
            } catch (ProxmoxException) {
                $timedOut && $this->timedOut($installation);

                return;
            }

            $status = GuestOutputs::masked($status, fn (string $text) => AppLogs::maskForInstallation($installation, $text, $outputs));
            $log = $this->logs->current($installation);

            if ($this->settle($installation, fn () => $this->installations->installed($installation, $outputs, $status['step']))) {
                $this->logs->finish($log, $outputs);
                app(OperationErrors::class)->appInstalled($installation);
            }

            return;
        }

        if ($timedOut) {
            $this->timedOut($installation);

            return;
        }

        $log = $this->logs->current($installation);
        $log !== null && $this->logs->follow($log);
        $installation->forceFill(['progress' => $status['progress'] ?? $installation->progress, 'step' => $status['step'] ?? $installation->step])->save();
    }

    private function timedOut(AppInstallation $installation): void
    {
        $log = $this->logs->current($installation);

        $settled = $this->settle($installation, function () use ($installation): void {
            $this->installations->failed($installation, __('The installation did not finish within :minutes minutes.', ['minutes' => (string) $installation->timeoutMinutes()]));
            StopAppScript::dispatch($installation->id, AppGuest::installName($installation->uuid, $installation->attempts));
        });

        if ($settled) {
            $this->logs->finish($log);
            app(OperationErrors::class)->appInstallFailed($installation, (string) $installation->error, $installation->step);
        }
    }

    /**
     * Record an outcome only while the installation still installs, checked under its
     * row lock: a cancel, reinstall, terminate, restore or rollback may have ended it
     * while the guest was read, and some of those never take the pollers' cache lock.
     *
     * @param  Closure(): void  $write
     * @return bool whether it was recorded
     */
    private function settle(AppInstallation $installation, Closure $write): bool
    {
        return DB::transaction(function () use ($installation, $write): bool {
            $status = AppInstallation::query()->whereKey($installation->id)->lockForUpdate()->value('status');

            if ($status !== AppInstallationStatus::Installing) {
                return false;
            }

            $write();

            return true;
        });
    }
}

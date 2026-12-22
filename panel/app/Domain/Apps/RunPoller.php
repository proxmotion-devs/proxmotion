<?php

declare(strict_types=1);

namespace App\Domain\Apps;

use App\Domain\Errors\OperationErrors;
use App\Enums\AppRunKind;
use App\Enums\AppRunStatus;
use App\Jobs\StopAppScript;
use App\Models\AppInstallation;
use App\Models\AppRun;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\VmOwnership;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\Resources\GuestAgentResource;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Follows a running uninstall or action (docs/adr/0016 §4) through its
 * status.json in runs/<run>/. A finished action keeps its declared outputs
 * (encrypted); a finished uninstall removes the installation's directory,
 * which holds its inputs and outputs. Past its timeout the run fails, also
 * when the agent stopped answering, and the script is stopped (docs/adr/0030).
 */
final readonly class RunPoller
{
    public function __construct(
        private ProxmoxClientFactory $clients,
        private AppRuns $runs,
        private AppLogs $logs,
    ) {}

    /**
     * One poll at a time per run: apps:poll and an administrator watching
     * the log (docs/adr/0021) may ask at the same moment.
     */
    public function poll(AppRun $run): void
    {
        Cache::lock('app-run-poll:'.$run->id, 120)->get(fn () => $this->pollNow($run->refresh()));
    }

    private function pollNow(AppRun $run): void
    {
        if ($run->status !== AppRunStatus::Running) {
            return;
        }

        $server = $run->installation->server;
        $client = $this->clients->forCluster($server->cluster);
        $agent = $client->guestAgent($server->node->name);
        $timedOut = $run->deadline()?->isPast() ?? false;

        // Nothing is read from a VM that is not the server's: as if it did not answer.
        try {
            app(VmOwnership::class)->assertServer($client, $server);
        } catch (ForeignVm|ProxmoxException) {
            $timedOut && $this->timedOut($run);

            return;
        }
        $directory = $run->guestDirectory();

        try {
            // A failed runner copies the log's last line into the message, which is
            // stored, sent to billing systems and webhooks and mailed: masked like the log.
            $status = GuestOutputs::status($agent, $server->vmid, $directory);
            // A failure may name secret outputs the script reported before it failed.
            $reported = $status['state'] === 'failed' ? AppLogs::reportedSecrets($agent, $server->vmid, $directory, $run->declaredOutputs()) : [];
            $status = GuestOutputs::masked($status, fn (string $text) => AppLogs::mask(AppLogs::maskForRun($run, $text), $reported));
        } catch (ProxmoxException) {
            $timedOut && $this->timedOut($run);

            return;
        }

        if ($status['state'] === 'failed') {
            if ($this->settle($run, fn () => $this->runs->failed($run, $status['message'] ?? 'The script failed.', $status['step']))) {
                $this->logs->finish($run->log);
                app(OperationErrors::class)->appRunFailed($run, $status['message'] ?? 'The script failed.', $status['step']);
            }

            return;
        }

        if ($status['state'] === 'succeeded') {
            try {
                $outputs = GuestOutputs::read($agent, $server->vmid, $directory, $run->declaredOutputs());
            } catch (ProxmoxException) {
                $timedOut && $this->timedOut($run);

                return;
            }

            $status = GuestOutputs::masked($status, fn (string $text) => AppLogs::maskForRun($run, $text, $outputs));
            $settled = $this->settle($run, fn () => $this->runs->succeeded($run, $outputs, $status['step']));

            if ($settled) {
                $this->logs->finish($run->log, $outputs);
                app(OperationErrors::class)->appRunSucceeded($run);

                if ($run->kind === AppRunKind::Uninstall) {
                    $this->removeDirectory($agent, $server->vmid, $run->installation);
                }
            }

            return;
        }

        if ($timedOut) {
            $this->timedOut($run);

            return;
        }

        $run->log !== null && $this->logs->follow($run->log);
        $run->forceFill(['progress' => $status['progress'] ?? $run->progress, 'step' => $status['step'] ?? $run->step])->save();
    }

    /**
     * Best effort: a directory left behind is harmless to the panel.
     */
    private function removeDirectory(GuestAgentResource $agent, int $vmid, AppInstallation $installation): void
    {
        try {
            $agent->run($vmid, AppGuest::removeCommand($installation->platform(), $installation->guestDirectory()));
        } catch (ProxmoxException $e) {
            report($e);
        }
    }

    private function timedOut(AppRun $run): void
    {
        $settled = $this->settle($run, function () use ($run): void {
            $this->runs->failed($run, __('The script did not finish within :minutes minutes.', ['minutes' => (string) $run->timeoutMinutes()]));
            StopAppScript::dispatch($run->installation->id, AppGuest::runName($run->uuid));
        });

        if ($settled) {
            $this->logs->finish($run->log);
            app(OperationErrors::class)->appRunFailed($run, (string) $run->error, $run->step);
        }
    }

    /**
     * Record an outcome only while the run still runs, checked under its row lock:
     * a cancel or a wiped server may have ended it while the guest was read.
     *
     * @param  Closure(): void  $write
     * @return bool whether it was recorded
     */
    private function settle(AppRun $run, Closure $write): bool
    {
        return DB::transaction(function () use ($run, $write): bool {
            if (AppRun::query()->whereKey($run->id)->lockForUpdate()->value('status') !== AppRunStatus::Running) {
                return false;
            }

            $write();

            return true;
        });
    }
}

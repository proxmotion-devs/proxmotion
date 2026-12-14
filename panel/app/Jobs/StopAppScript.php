<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Apps\AppLogs;
use App\Domain\Apps\AppStopper;
use App\Enums\ServerStatus;
use App\Models\AppInstallation;
use App\Models\AppLog;
use App\Provisioning\Exceptions\ForeignVm;
use App\Proxmox\Exceptions\ProxmoxException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Stops an app script inside the server after a timeout or a cancel
 * (docs/adr/0030). The name is fixed when the job is queued, so a retry that
 * started meanwhile keeps running. A stop that never reaches the server is
 * covered by the next start, which stops earlier scripts first.
 */
class StopAppScript implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    private const int RETRY_SECONDS = 60;

    /**
     * @param  int|null  $logId  a log still open (a cancel): copied to its end after the stop,
     *                           here rather than in the request that cancelled it
     */
    public function __construct(public int $installationId, public string $name, public ?int $logId = null) {}

    public function handle(AppStopper $stopper, AppLogs $logs): void
    {
        $installation = AppInstallation::query()->with(['server.cluster', 'server.node', 'version'])->find($this->installationId);
        $log = $this->logId === null ? null : AppLog::query()->whereKey($this->logId)->whereNull('completed_at')->first();

        if ($installation === null || in_array($installation->server->status, [ServerStatus::Terminating, ServerStatus::Terminated], true)) {
            $log?->forceFill(['completed_at' => now()])->save();

            return;
        }

        try {
            $stopper->stop($installation, [$this->name]);
        } catch (ForeignVm) {
            // The VMID holds another VM now: nothing of this server runs there.
        } catch (ProxmoxException) {
            // The agent did not answer for a moment, or the script outlived the stop: try again later.
            if ($this->attempts() < $this->tries) {
                $this->release(self::RETRY_SECONDS);

                return;
            }
        }

        $logs->finish($log);
    }
}

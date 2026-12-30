<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Errors\OperationErrors;
use App\Domain\Installation\AgentClient;
use App\Domain\Installation\ManagedUpgrades;
use App\Models\AuditLog;
use App\Models\HostUpgrade;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SubmitHostUpgrade implements ShouldQueue
{
    use Queueable;

    public int $timeout = 360;

    public function __construct(public int $upgradeId) {}

    public function handle(AgentClient $agent, ManagedUpgrades $managed): void
    {
        $upgrade = HostUpgrade::findOrFail($this->upgradeId);
        if (! in_array($upgrade->status, ['queued', 'running'], true)) {
            return;
        }
        $user = User::find($upgrade->user_id);
        try {
            if ($upgrade->status === 'queued') {
                // Try the durable operation first: a previous delivery may have
                // started it before PHP or the database became unavailable.
                try {
                    $agent->request('operation.status', ['operation' => $upgrade->plan]);
                } catch (Throwable) {
                    if ($user === null || ! $managed->ready($user, $upgrade->target, $upgrade->channel, $upgrade->confirmed_at)) {
                        throw new \RuntimeException;
                    }
                    $agent->request('upgrade.start', ['version' => $upgrade->target, 'plan' => $upgrade->plan], $upgrade->uuid);
                }
                $upgrade->forceFill(['status' => 'running'])->save();
                AuditLog::record('panel.upgrade_started', $user, null, ['target' => $upgrade->target, 'operation' => $upgrade->plan]);
            }
            $observation = $agent->request('operation.status', ['operation' => $upgrade->plan]);
            $phase = $observation['phase'] ?? 'running';
            $terminal = in_array($phase, ['succeeded', 'failed'], true);
            $upgrade->forceFill(['status' => $terminal ? $phase : 'running', 'observation' => $observation])->save();
            if ($terminal) {
                AuditLog::record('panel.upgrade_'.$phase, $user, null, ['target' => $upgrade->target, 'operation' => $upgrade->plan, 'finished_at' => $observation['finished_at'] ?? null]);
                $phase === 'succeeded'
                    ? app(OperationErrors::class)->panelUpgraded()
                    : app(OperationErrors::class)->panelUpgradeFailed($upgrade->target, null, $upgrade);
            } else {
                self::dispatch($upgrade->id)->delay(now()->addSeconds(15));
            }
        } catch (Throwable) {
            if ($upgrade->status === 'running') {
                self::dispatch($upgrade->id)->delay(now()->addMinute());
            } else {
                $upgrade->forceFill(['status' => 'failed'])->save();
                AuditLog::record('panel.upgrade_failed', $user, null, ['target' => $upgrade->target, 'operation' => $upgrade->plan]);
                app(OperationErrors::class)->panelUpgradeFailed($upgrade->target, 'The upgrade could not be started.', $upgrade);
            }
        }
    }

    /**
     * The job itself was lost, e.g. its worker was killed: left open, its
     * upgrade would block every later one. The agent knows how one that
     * started ended.
     */
    public function failed(?Throwable $error): void
    {
        $upgrade = HostUpgrade::query()->find($this->upgradeId);

        // One still queued asks the agent first, and starts nothing once the confirmation is too old.
        if (in_array($upgrade?->status, ['queued', 'running'], true)) {
            self::dispatch($this->upgradeId)->delay(now()->addMinute());
        }
    }
}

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
use Illuminate\Support\Facades\DB;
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
        $upgrade->touch();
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
                if (HostUpgrade::query()->whereKey($upgrade->id)->where('status', 'queued')->update(['status' => 'running']) > 0) {
                    AuditLog::record('panel.upgrade_started', $user, null, ['target' => $upgrade->target, 'operation' => $upgrade->plan]);
                }
                $upgrade->refresh();
            }
            $observation = $agent->request('operation.status', ['operation' => $upgrade->plan]);
            $phase = $observation['phase'] ?? 'running';
            if (in_array($phase, ['succeeded', 'failed'], true)) {
                $this->finish($upgrade, $phase, $user, $observation);
            } else {
                $upgrade->forceFill(['status' => 'running', 'observation' => $observation])->save();
                self::dispatch($upgrade->id)->delay(now()->addSeconds(15));
            }
        } catch (Throwable) {
            if ($upgrade->status === 'running') {
                self::dispatch($upgrade->id)->delay(now()->addMinute());
            } else {
                $this->finish($upgrade, 'failed', $user, null, 'The upgrade could not be started.');
            }
        }
    }

    /**
     * Records the end once: two jobs may follow the same upgrade (ManagedUpgrades::resume()).
     *
     * @param  array<string, mixed>|null  $observation  what the agent said, null when nothing was started
     */
    private function finish(HostUpgrade $upgrade, string $status, ?User $user, ?array $observation, ?string $reason = null): void
    {
        $ended = DB::transaction(function () use ($upgrade, $status, $user, $observation): bool {
            $current = HostUpgrade::query()->whereKey($upgrade->id)->lockForUpdate()->first();
            if ($current === null || ! in_array($current->status, ['queued', 'running'], true)) {
                return false;
            }
            $current->forceFill(['status' => $status, ...($observation === null ? [] : ['observation' => $observation])])->save();
            AuditLog::record('panel.upgrade_'.$status, $user, null, ['target' => $current->target, 'operation' => $current->plan]
                + ($observation === null ? [] : ['finished_at' => $observation['finished_at'] ?? null]));

            return true;
        });
        if (! $ended) {
            return;
        }
        $status === 'succeeded'
            ? app(OperationErrors::class)->panelUpgraded()
            : app(OperationErrors::class)->panelUpgradeFailed($upgrade->target, $reason, $upgrade->refresh());
    }
}

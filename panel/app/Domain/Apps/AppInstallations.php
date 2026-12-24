<?php

declare(strict_types=1);

namespace App\Domain\Apps;

use App\Domain\Notifications\AdminNotifier;
use App\Domain\Webhooks\Webhooks;
use App\Enums\AppInstallationStatus;
use App\Enums\AppInstallMode;
use App\Enums\AppRunStatus;
use App\Models\AppInstallation;
use App\Models\AppRun;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Finishes installations (docs/adr/0015) and tells the billing system
 * through webhooks (app.installed, app.failed). A webhook problem never
 * changes the installation.
 */
final readonly class AppInstallations
{
    public function __construct(
        private Webhooks $webhooks,
        private AdminNotifier $notifier,
        private AppLogs $logs,
        private AppRuns $runs,
    ) {}

    /**
     * Whether an app script is queued or running on the server: an
     * installation, uninstall or upgrade, or a run. Operations that replace
     * the server's disk or stop it (moves, snapshot rollbacks) wait for it.
     */
    public static function scriptRunning(Server $server): bool
    {
        return self::withRunningScripts([$server->id]) !== [];
    }

    /**
     * @param  list<int>  $serverIds
     * @return list<int> those of them scriptRunning() is true for
     */
    public static function withRunningScripts(array $serverIds): array
    {
        $installing = AppInstallation::query()->whereIn('server_id', $serverIds)
            ->whereIn('status', [AppInstallationStatus::Queued, AppInstallationStatus::Installing, AppInstallationStatus::Uninstalling, AppInstallationStatus::Upgrading])
            ->pluck('server_id');
        $running = AppInstallation::query()->whereIn('server_id', $serverIds)
            ->whereIn('id', AppRun::query()->whereIn('status', [AppRunStatus::Queued, AppRunStatus::Running])->select('app_installation_id'))
            ->pluck('server_id');

        return array_values($installing->merge($running)->map(intval(...))->unique()->all());
    }

    /**
     * @param  array<string, array{type: string, value: string, filename?: string|null}>  $outputs
     */
    public function installed(AppInstallation $installation, array $outputs, ?string $step = null): void
    {
        $installation->forceFill([
            'status' => AppInstallationStatus::Installed,
            'progress' => 100,
            'step' => Str::limit($step ?? 'Installed', 197),
            'error' => null,
            'outputs' => $outputs,
            'finished_at' => now(),
        ])->save();

        $this->notify($installation);
    }

    public function failed(AppInstallation $installation, string $error, ?string $step = null): void
    {
        $installation->forceFill([
            'status' => AppInstallationStatus::Failed,
            'step' => $step === null ? $installation->step : Str::limit($step, 197),
            'error' => Str::limit($error, 997),
            'finished_at' => now(),
        ])->save();

        $this->notify($installation);
        $this->notifier->appInstallFailed($installation);
    }

    /**
     * The server's system was replaced or deleted (reinstall, terminate): a
     * running installation fails, the others are gone with the old system.
     *
     * @param  bool  $keepOrdered  keep the app queued for the new system (a reinstall with an app)
     */
    public function serverWiped(Server $server, string $reason, bool $keepOrdered = false): void
    {
        foreach ($server->appInstallations()->pluck('id') as $installationId) {
            DB::transaction(function () use ($installationId, $reason, $keepOrdered): void {
                $installation = AppInstallation::query()->with('recipe')->whereKey($installationId)->lockForUpdate()->first();

                if ($installation === null) {
                    return;
                }

                if ($keepOrdered && $installation->mode === AppInstallMode::Order && $installation->status === AppInstallationStatus::Queued) {
                    return;
                }

                // Uninstalls, upgrades and actions end with the system they ran on (docs/adr/0016 §4),
                // with their own webhooks; an uninstall or upgrade leaves the installation
                // uninstall_failed or upgrade_failed, so it is not reported as a failed install.
                foreach ($installation->runs()->whereIn('status', [AppRunStatus::Queued, AppRunStatus::Running])->lockForUpdate()->get() as $run) {
                    $this->runs->failed($run->setRelation('installation', $installation), $reason);
                }

                // Uninstalling or upgrading without a run left to fail: not a failed install either.
                if (in_array($installation->status, [AppInstallationStatus::Uninstalling, AppInstallationStatus::Upgrading], true)) {
                    $installation->forceFill(['status' => AppInstallationStatus::Removed, 'finished_at' => now()])->save();
                }

                if ($installation->status->isBusy()) {
                    $this->failed($installation, $reason);
                }

                $this->logs->closeAll($installation);

                if ($installation->status !== AppInstallationStatus::Removed) {
                    $installation->forceFill(['status' => AppInstallationStatus::Removed])->save();
                }
            });
        }
    }

    private function notify(AppInstallation $installation): void
    {
        try {
            $this->webhooks->appFinished($installation);
        } catch (Throwable $e) {
            report($e);
        }
    }
}

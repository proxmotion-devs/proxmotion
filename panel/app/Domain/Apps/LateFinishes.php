<?php

declare(strict_types=1);

namespace App\Domain\Apps;

use App\Enums\AppInstallationStatus;
use App\Enums\AppRunKind;
use App\Enums\AppRunStatus;
use App\Models\AppInstallation;
use App\Models\AppLog;
use App\Models\AppRun;
use App\Models\AuditLog;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\VmOwnership;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A cancel that came too late (docs/adr/0030 §4): the script had already
 * finished successfully when it was cancelled, between two polls. Once the
 * stop job found nothing left to stop, the script's status.json is read
 * again; when it says it succeeded, the installation or run is recorded as
 * the script left it, as the poller would have. Without this, a finished
 * uninstall stayed uninstall_failed although the app was gone, and a
 * finished upgrade kept the old version although the new one ran.
 *
 * Only while nothing moved since the cancel: the installation still failed
 * with the same attempt, or the run is still its latest and the installation
 * still in the state the cancel left. A status that is not a success keeps
 * the cancel.
 */
final readonly class LateFinishes
{
    public function __construct(
        private ProxmoxClientFactory $clients,
        private AppInstallations $installations,
        private AppRuns $runs,
        private AppLogs $logs,
    ) {}

    /**
     * @throws ProxmoxException when the agent does not answer
     */
    public function installation(AppInstallation $installation, int $attempt, ?AppLog $log): void
    {
        Cache::lock('app-installation-poll:'.$installation->id, 120)->get(function () use ($installation, $attempt, $log) {
            $installation->refresh();

            if ($installation->status !== AppInstallationStatus::Failed || $installation->attempts !== $attempt || $installation->runs()->exists()) {
                return;
            }

            $read = $this->read($installation, $installation->guestDirectory(), 'installed', $installation->version->recipe()->outputs, fn (string $text, array $outputs = []) => AppLogs::maskForInstallation($installation, $text, $outputs));

            if ($read === null) {
                return;
            }

            // Checked again under the row lock: a retry, reinstall or terminate may have
            // moved it while the guest was read, and those never take the cache lock.
            $settled = DB::transaction(function () use ($installation, $attempt, $read): bool {
                $current = AppInstallation::query()->whereKey($installation->id)->lockForUpdate()->first();

                if ($current === null || $current->status !== AppInstallationStatus::Failed || $current->attempts !== $attempt || $current->runs()->exists()) {
                    return false;
                }

                $this->installations->installed($installation, $read['outputs'], $read['step']);
                AuditLog::record('app.cancel_too_late', null, $installation->server, ['app' => $installation->recipe->slug, 'installation' => $installation->uuid]);

                return true;
            });

            if ($settled) {
                // Finish the log outside the row lock: reading it talks to the guest agent.
                $this->logs->finish($log, $read['outputs']);
            }
        });
    }

    /**
     * @throws ProxmoxException when the agent does not answer
     */
    public function run(AppRun $run, ?AppLog $log): void
    {
        Cache::lock('app-run-poll:'.$run->id, 120)->get(function () use ($run, $log) {
            $run->refresh();
            $installation = $run->installation;
            $expected = match ($run->kind) {
                AppRunKind::Uninstall => AppInstallationStatus::UninstallFailed,
                AppRunKind::Upgrade => AppInstallationStatus::UpgradeFailed,
                AppRunKind::Action => AppInstallationStatus::Installed,
            };
            $latest = $installation->runs()->max('id') === $run->id;

            if ($run->status !== AppRunStatus::Failed || $installation->status !== $expected || ! $latest) {
                return;
            }

            $read = $this->read($installation, $run->guestDirectory(), 'succeeded', $run->declaredOutputs(), fn (string $text, array $outputs = []) => AppLogs::maskForRun($run, $text, $outputs));

            if ($read === null) {
                return;
            }

            // Checked again under the rows' locks, as for installations.
            $settled = DB::transaction(function () use ($run, $installation, $expected, $read): bool {
                $current = AppInstallation::query()->whereKey($installation->id)->lockForUpdate()->first();
                $currentRun = AppRun::query()->whereKey($run->id)->lockForUpdate()->first();

                if ($current === null || $currentRun === null || $currentRun->status !== AppRunStatus::Failed
                    || $current->status !== $expected || $current->runs()->max('id') !== $run->id) {
                    return false;
                }

                $this->runs->succeeded($run, $read['outputs'], $read['step']);
                AuditLog::record('app.cancel_too_late', null, $installation->server, [
                    'app' => $installation->recipe->slug,
                    'installation' => $installation->uuid,
                    'run' => $run->uuid,
                    'kind' => $run->kind->value,
                ]);

                return true;
            });

            if ($settled) {
                // Finish the log outside the row locks (and before removing an uninstalled app's directory).
                $this->logs->finish($log, $read['outputs']);

                if ($run->kind === AppRunKind::Uninstall) {
                    $this->removeDirectory($installation);
                }
            }
        });
    }

    /**
     * The step and outputs of a script whose status says $success, else null.
     *
     * @param  list<RecipeOutput>  $declared
     * @param  callable(string, array<string, array{type: string, value: string, filename?: string|null}>): string  $mask
     * @return array{step: string|null, outputs: array<string, array{type: string, value: string, filename?: string|null}>}|null
     *
     * @throws ProxmoxException
     */
    private function read(AppInstallation $installation, string $directory, string $success, array $declared, callable $mask): ?array
    {
        $server = $installation->server;
        $client = $this->clients->forCluster($server->cluster);

        try {
            app(VmOwnership::class)->assertServer($client, $server);
        } catch (ForeignVm) {
            return null;
        }

        $agent = $client->guestAgent($server->node->name);
        $rawStatus = GuestOutputs::status($agent, $server->vmid, $directory);

        if ($rawStatus['state'] !== $success) {
            return null;
        }

        $outputs = GuestOutputs::read($agent, $server->vmid, $directory, $declared);
        $status = GuestOutputs::masked($rawStatus, fn (string $text): string => $mask($text, $outputs));

        return ['step' => $status['step'], 'outputs' => $outputs];
    }

    /**
     * Best effort, like RunPoller: a directory left behind is harmless.
     */
    private function removeDirectory(AppInstallation $installation): void
    {
        $server = $installation->server;

        try {
            $this->clients->forCluster($server->cluster)->guestAgent($server->node->name)
                ->run($server->vmid, AppGuest::removeCommand($installation->platform(), $installation->guestDirectory()));
        } catch (ProxmoxException $e) {
            report($e);
        }
    }
}

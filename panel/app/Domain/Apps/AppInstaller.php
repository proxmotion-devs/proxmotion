<?php

declare(strict_types=1);

namespace App\Domain\Apps;

use App\Enums\AppEntitlementSource;
use App\Enums\AppInstallationStatus;
use App\Enums\AppInstallMode;
use App\Enums\NetworkModel;
use App\Enums\ServerStatus;
use App\Enums\TaskType;
use App\Models\ApiToken;
use App\Models\AppInstallation;
use App\Models\AppRecipe;
use App\Models\AppRecipeVersion;
use App\Models\AuditLog;
use App\Models\OsTemplate;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Exceptions\TaskAlreadyRunning;
use App\Provisioning\TaskRunner;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records an app installation and queues the install_app task that starts
 * the installer inside the server (docs/adr/0015). One app installs at a time
 * per server; apps:poll follows the rest.
 */
final readonly class AppInstaller
{
    public function __construct(
        private AppEligibility $eligibility,
        private InputValidator $inputs,
        private TaskRunner $tasks,
        private AppEntitlements $entitlements,
    ) {}

    /**
     * @param  array<array-key, mixed>  $inputs  as given by the billing system or administrator
     *
     * @throws ValidationException for invalid inputs
     * @throws AppNotEligible
     * @throws AppInstallConflict
     * @throws TaskAlreadyRunning
     * @throws ProvisioningException when the server is not active
     */
    public function install(Server $server, AppRecipe $app, array $inputs, User|ApiToken $actor, ?string $ipAddress): AppInstallation
    {
        $this->ensureActive($server);

        $problem = $this->eligibility->forServer($app, $server);

        if ($problem !== null) {
            throw $problem;
        }

        $values = $this->inputs->validate($app->recipe(), $inputs);
        $installation = $this->queue($server, $app, $app->current(), $values, $actor, trial: false);

        AuditLog::record('app.install_requested', $actor, $server, ['app' => $app->slug, 'installation' => $installation->uuid], $ipAddress);

        return $installation;
    }

    /**
     * Install a trial version (a frozen copy of a draft, AppTrials) on a test
     * server (docs/adr/0018 §7). The installation is flagged as a trial.
     *
     * @param  array<array-key, mixed>  $inputs  as given by the administrator
     *
     * @throws ValidationException for invalid inputs
     * @throws AppNotEligible
     * @throws AppInstallConflict
     * @throws TaskAlreadyRunning
     * @throws ProvisioningException when the server is not an active test server
     */
    public function installTrial(Server $server, AppRecipeVersion $version, array $inputs, User $admin, ?string $ipAddress): AppInstallation
    {
        $this->ensureTestServer($server);
        $this->ensureActive($server);
        $app = $version->app;

        $problem = $this->eligibility->forTrial($app, $version, $server);

        if ($problem !== null) {
            throw $problem;
        }

        $values = $this->inputs->validate($version->recipe(), $inputs);
        $installation = $this->queue($server, $app, $version, $values, $admin, trial: true);

        AuditLog::record('app.trial_requested', $admin, $server, ['app' => $app->slug, 'version' => $version->version, 'installation' => $installation->uuid], $ipAddress);

        return $installation;
    }

    /**
     * @param  array<string, string|int|bool>  $values
     *
     * @throws AppInstallConflict
     * @throws TaskAlreadyRunning
     */
    private function queue(Server $server, AppRecipe $app, AppRecipeVersion $version, array $values, User|ApiToken $actor, bool $trial): AppInstallation
    {
        $this->ensureNothingRunning($server);
        $this->ensureNotInstalled($server, $app->id);

        return DB::transaction(function () use ($server, $app, $version, $values, $actor, $trial) {
            $installation = new AppInstallation;
            $installation->forceFill([
                'server_id' => $server->id,
                'app_recipe_id' => $app->id,
                'app_recipe_version_id' => $version->id,
                'status' => AppInstallationStatus::Queued,
                'is_trial' => $trial,
                'inputs' => $values,
                'user_id' => $actor instanceof User ? $actor->id : null,
                'api_token_id' => $actor instanceof ApiToken ? $actor->id : null,
            ])->save();

            return $this->start($installation, $actor);
        });
    }

    /**
     * Check an app chosen with a new system (a new server or a reinstall,
     * docs/adr/0016 §5) before anything is reserved or changed.
     *
     * @param  array<array-key, mixed>  $inputs  as given by the billing system or administrator
     * @param  Server|null  $server  the server being reinstalled; a paid app needs its entitlement (docs/adr/0019)
     * @return array<string, string|int|bool> the validated inputs
     *
     * @throws ValidationException for invalid inputs (under app_inputs.<key>)
     * @throws AppNotEligible
     */
    public function validateOrdered(AppRecipe $app, array $inputs, OsTemplate $osTemplate, int $cores, int $memoryMib, int $diskMib, NetworkModel $networkModel, ?Server $server = null): array
    {
        $problem = $this->eligibility->forOrder($app, $osTemplate, $cores, $memoryMib, $diskMib, $networkModel, $server);

        if ($problem !== null) {
            throw $problem;
        }

        return $this->inputs->validate($app->recipe(), $inputs, 'app_inputs');
    }

    /**
     * Record an app chosen with a new system. The create or reinstall
     * pipeline starts it once the guest agent answers (docs/adr/0004).
     * Call inside the transaction that queues that task.
     *
     * @param  array<string, string|int|bool>  $values  from validateOrdered()
     * @param  bool  $newServer  a new order, which paid for a paid app; a reinstall must still hold its right
     *
     * @throws AppNotEntitled when a reinstall's paid app lost its entitlement since validateOrdered()
     */
    public function queueOrdered(Server $server, AppRecipe $app, array $values, User|ApiToken|null $actor, ?string $ipAddress, bool $newServer = false): AppInstallation
    {
        $paid = $app->recipe()->billing === 'paid';

        // Checked again under the entitlement's lock: a revoke between validateOrdered()
        // and here must refuse the reinstall, never grant the right back.
        if ($paid && ! $newServer && ! $server->appEntitlements()->active()->where('app_recipe_id', $app->id)->lockForUpdate()->exists()) {
            throw new AppNotEntitled('This app has to be bought for the server first.');
        }

        $this->dropOrdered($server);

        $installation = new AppInstallation;
        $installation->forceFill([
            'server_id' => $server->id,
            'app_recipe_id' => $app->id,
            'app_recipe_version_id' => $app->current()->id,
            'status' => AppInstallationStatus::Queued,
            'mode' => AppInstallMode::Order,
            'inputs' => $values,
            'user_id' => $actor instanceof User ? $actor->id : null,
            'api_token_id' => $actor instanceof ApiToken ? $actor->id : null,
        ])->save();

        AuditLog::record('app.install_requested', $actor, $server, ['app' => $app->slug, 'installation' => $installation->uuid, 'mode' => AppInstallMode::Order->value], $ipAddress);

        // The order paid for a paid app (docs/adr/0019); a reinstall already had the right.
        if ($paid && $newServer) {
            $this->entitlements->grant($server, $app, AppEntitlementSource::Order, $actor, null, $ipAddress);
        }

        return $installation;
    }

    /**
     * Forget an app queued for a system that never booted (a failed
     * creation) when the server gets another one.
     */
    public function dropOrdered(Server $server): void
    {
        $server->appInstallations()
            ->where('mode', AppInstallMode::Order)
            ->where('status', AppInstallationStatus::Queued)
            ->update(['status' => AppInstallationStatus::Removed, 'finished_at' => now()]);
    }

    /**
     * Run a failed installation again with the same inputs and recipe version.
     *
     * @throws AppNotEligible
     * @throws AppInstallConflict
     * @throws TaskAlreadyRunning
     * @throws ProvisioningException
     */
    public function retry(AppInstallation $installation, User|ApiToken $actor, ?string $ipAddress): AppInstallation
    {
        $server = $installation->server;

        if ($installation->status !== AppInstallationStatus::Failed) {
            throw new AppInstallConflict('Only a failed installation can be retried.');
        }

        if ($installation->is_trial) {
            $this->ensureTestServer($server);
        }

        $this->ensureActive($server);

        $problem = $installation->is_trial
            ? $this->eligibility->forTrial($installation->recipe, $installation->version, $server)
            : $this->eligibility->forServer($installation->recipe, $server, $installation->version, $installation->mode);

        if ($problem !== null) {
            throw $problem;
        }

        $this->ensureNothingRunning($server);
        // Another installation of the app may have succeeded since this one failed.
        $this->ensureNotInstalled($server, $installation->app_recipe_id);

        $installation = DB::transaction(fn () => $this->start($installation, $actor, function (AppInstallation $current): void {
            // Read again under its lock: two retries at once, or one racing a
            // cancel or a reinstall, start at most one installer.
            if ($current->status !== AppInstallationStatus::Failed) {
                throw new AppInstallConflict('Only a failed installation can be retried.');
            }

            $current->forceFill([
                'status' => AppInstallationStatus::Queued,
                'progress' => 0,
                'step' => null,
                'error' => null,
                'finished_at' => null,
            ])->save();
        }));

        AuditLog::record('app.install_retried', $actor, $server, ['app' => $installation->recipe->slug, 'installation' => $installation->uuid], $ipAddress);

        return $installation;
    }

    /**
     * @param  (Closure(AppInstallation): void)|null  $prepare  checks and changes an existing installation under its lock
     */
    private function start(AppInstallation $installation, User|ApiToken $actor, ?Closure $prepare = null): AppInstallation
    {
        // Refuses while another task runs or the server is no longer active, which rolls
        // the installation back. The checks made before are made again under the
        // server's lock, so two requests at once never both start an installer.
        $task = $this->tasks->start(
            $installation->server,
            TaskType::InstallApp,
            $actor,
            input: ['installation' => $installation->uuid],
            allowedFrom: [ServerStatus::Active],
            guard: function (Server $current) use ($installation, $prepare): void {
                if ($prepare !== null) {
                    $locked = AppInstallation::query()->whereKey($installation->id)->lockForUpdate()->firstOrFail();
                    $prepare($locked);
                    $installation->setRawAttributes($locked->getAttributes(), true);
                }

                $this->ensureNothingRunning($current, except: $installation);
                $this->ensureNotInstalled($current, $installation->app_recipe_id, except: $installation);

                if (! $installation->is_trial) {
                    $active = (bool) AppRecipe::query()->whereKey($installation->app_recipe_id)->lockForUpdate()->value('is_active');

                    if (! $active) {
                        throw new AppNotEligible('This app is not available.');
                    }

                    if ($installation->version->recipe()->billing === 'paid'
                        && ! $current->appEntitlements()->active()->where('app_recipe_id', $installation->app_recipe_id)->lockForUpdate()->exists()) {
                        throw new AppNotEntitled('This app has to be bought for the server first.');
                    }
                }
            },
        );
        $installation->forceFill(['task_id' => $task->id])->save();

        return $installation;
    }

    private function ensureActive(Server $server): void
    {
        if ($server->status !== ServerStatus::Active) {
            throw ProvisioningException::notWhile($server);
        }
    }

    private function ensureTestServer(Server $server): void
    {
        if (! $server->is_test) {
            throw new AppNotEligible('Drafts can only be tried on test servers.');
        }
    }

    private function ensureNothingRunning(Server $server, ?AppInstallation $except = null): void
    {
        $busy = $server->appInstallations()
            ->whereIn('status', AppInstallationStatus::busy())
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))
            ->exists();

        if ($busy) {
            throw new AppInstallConflict('Another app is still being installed on this server.');
        }
    }

    /**
     * @throws AppInstallConflict
     */
    private function ensureNotInstalled(Server $server, int $appRecipeId, ?AppInstallation $except = null): void
    {
        $installed = $server->appInstallations()
            ->where('app_recipe_id', $appRecipeId)
            ->whereIn('status', AppInstallationStatus::onServer())
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))
            ->exists();

        if ($installed) {
            throw new AppInstallConflict('This app is already installed on the server.');
        }
    }
}

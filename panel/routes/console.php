<?php

use App\Console\Commands\MeasureClock;
use App\Domain\Extensions\DeviceReader;
use App\Domain\Extensions\ExtensionCatalog;
use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\ExtensionProcess;
use App\Domain\Extensions\Modules;
use App\Domain\Health\Heartbeats;
use App\Domain\Infrastructure\NodeMaintenance;
use App\Domain\Installation\ComponentChecks;
use App\Domain\Installation\HostAdvisories;
use App\Domain\Installation\ManagedUpgrades;
use App\Domain\Installation\PanelUpdates;
use App\Domain\Installation\ProductNotices;
use App\Domain\Installation\ReleaseCatalog;
use App\Domain\Installation\UpgradePreflight;
use App\Domain\Notifications\Chats;
use App\Domain\Notifications\Notices;
use App\Domain\Settings\PanelSettings;
use App\Domain\Settings\ThemePackages;
use App\Enums\BulkItemStatus;
use App\Enums\BulkOperationStatus;
use App\Enums\MaintenanceWindowStatus;
use App\Enums\ServerMoveStatus;
use App\Enums\TaskStatus;
use App\Jobs\AdvanceBulkOperation;
use App\Jobs\AdvanceProvisioningBatch;
use App\Jobs\CopyTemplate;
use App\Jobs\HealthHeartbeat;
use App\Jobs\RefreshProductNotices;
use App\Jobs\RunServerTask;
use App\Jobs\StopMoveMigration;
use App\Models\AppLog;
use App\Models\AppRun;
use App\Models\AuditLog;
use App\Models\BulkOperation;
use App\Models\CapacitySample;
use App\Models\EnergyHour;
use App\Models\ExtensionDevice;
use App\Models\ExtensionReading;
use App\Models\GuestScriptLog;
use App\Models\IdempotencyKey;
use App\Models\MaintenanceWindow;
use App\Models\Notice;
use App\Models\ProvisioningBatch;
use App\Models\ServerDrift;
use App\Models\ServerMove;
use App\Models\Task;
use App\Models\TemplateCopy;
use App\Models\UsageRollup;
use App\Models\UsageSample;
use App\Models\UsageViolation;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('agent:preflight {target}', function (UpgradePreflight $preflight, PanelUpdates $updates): int {
    $target = $this->argument('target');
    if (! is_string($target)) {
        return 1;
    }
    $channel = ReleaseCatalog::channel($target);
    if ($channel === null) {
        return 1;
    }

    return UpgradePreflight::passed($preflight->check($target, $updates->newerVersions($channel))) ? 0 : 1;
})->purpose('Repeat all managed upgrade checks for the native agent');

Artisan::command('updates:check', function (PanelUpdates $updates): int {
    if (! $updates->check()) {
        $this->error('Update check failed or already running.');

        return 1;
    }
    $this->info($updates->available() ?? 'No newer release detected.');

    return 0;
})->purpose('Check the panel release channel without installing an upgrade');

// Upgrades started from the panel whose job was lost (docs/adr/0072).
Schedule::call(fn () => app(ManagedUpgrades::class)->resume())
    ->name('upgrades:resume')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('updates:check')->dailyAt('04:15')->when(fn (): bool => (bool) PanelSettings::get('update_checks'))->withoutOverlapping(10)->onOneServer();

Artisan::command('components:check {--scheduled}', function (ComponentChecks $checks): int {
    if (! $checks->check()) {
        $this->error('Component check failed or already running.');

        // ComponentChecks owns repeated failures. Avoid a generic error on the first miss.
        return $this->option('scheduled') ? 0 : 1;
    }

    return 0;
})->purpose('Check production packages for known vulnerabilities');

Artisan::command('chats:activity', function (Chats $chats): int {
    $chats->queueActivity();

    return 0;
})->purpose('Queue what is new in the activity log for Telegram and Discord');

// What still lasts and nobody has acknowledged (docs/adr/0096); notices are kept 90 days.
Artisan::command('notifications:remind', function (Notices $notices): void {
    $notices->release();
    $notices->remind();
})->purpose('Send reminders of lasting problems nobody has acknowledged');
Schedule::command('notifications:remind')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();
Schedule::command('model:prune', ['--model' => [Notice::class]])->daily()->withoutOverlapping(60)->onOneServer();

Schedule::command('chats:activity')->everyMinute()->when(fn (): bool => Chats::followActivity())->withoutOverlapping(5)->onOneServer();

// Advisories and support periods of PHP, the database, Redis, nginx and the rest of the host (docs/adr/0095).
Artisan::command('advisories:check', function (HostAdvisories $advisories): int {
    if (! $advisories->check()) {
        $this->error('Advisory check failed or already running.');

        return 1;
    }

    return 0;
})->purpose('Check the host software against public advisories and support periods');
// Spread public catalog requests over the quarter hour. No inventory leaves the panel.
Schedule::call(function (): void {
    foreach (array_keys(ProductNotices::PRODUCTS) as $index => $key) {
        RefreshProductNotices::dispatch($key)->delay(now()->addSeconds(35 * $index));
    }
})->name('security:catalog')->everyFifteenMinutes()->when(fn (): bool => (bool) PanelSettings::get('component_checks'))->onOneServer();

Schedule::command('advisories:check')->everyFifteenMinutes()->when(fn (): bool => (bool) PanelSettings::get('component_checks'))->runInBackground()->withoutOverlapping(10)->onOneServer();

// The signed list of approved and revoked extensions (docs/adr/0109 §10).
Artisan::command('extensions:catalog', function (ExtensionCatalog $catalog): int {
    if ($catalog->refresh()) {
        $this->info('The catalog is up to date.');

        return 0;
    }
    $this->error('The catalog could not be downloaded or its signature does not fit. The last one is kept.');

    return 1;
})->purpose('Download the signed catalog of extensions');
Schedule::command('extensions:catalog')->dailyAt('04:30')->when(fn (): bool => ExtensionCatalog::enabled())->withoutOverlapping(10)->onOneServer();

Schedule::command('components:check --scheduled')->everyFifteenMinutes()->when(fn (): bool => (bool) PanelSettings::get('component_checks'))->runInBackground()->withoutOverlapping(10)->onOneServer();
Schedule::call(fn () => app(ThemePackages::class)->refreshInstalled())
    ->name('themes:verify')->hourly()->withoutOverlapping(10)->onOneServer();

// Internet time (docs/adr/0077): each host has a clock of its own, so not onOneServer; also while the panel is down.
Schedule::command('clock:measure')->everyMinute()->when(fn (): bool => MeasureClock::due())->withoutOverlapping(2)->evenInMaintenanceMode();

Schedule::call(fn () => Heartbeats::beat('scheduler'))
    ->name('health:scheduler')->everyMinute();
// Not an arrow function: the event would keep the pending dispatch, and queue it only when schedule:run ends a minute later.
Schedule::call(function (): void {
    HealthHeartbeat::dispatch();
})
    ->name('health:worker')->everyMinute();

// Sync in the background so a slow Proxmox storage cannot delay usage collection.
// The lock expires: a killed run (a deploy, the OOM killer) must not stop syncs for a day (the default).
Schedule::command('infra:sync')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer()->runInBackground();

// Sample traffic before the dashboard reads individual nodes, which may also be slow (docs/adr/0039).
Schedule::command('usage:collect')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();

// Drop stored answers of the billing API's idempotent requests after a day (docs/adr/0008).
Schedule::command('model:prune', ['--model' => [IdempotencyKey::class]])->hourly()->withoutOverlapping(30)->onOneServer();

// Drop webhook deliveries after 30 days (docs/adr/0013).
Schedule::command('model:prune', ['--model' => [WebhookDelivery::class]])->daily()->withoutOverlapping(60)->onOneServer();

// Drop the logs of app scripts and guest scripts after 90 days (docs/adr/0021, 0023).
Schedule::command('model:prune', ['--model' => [AppLog::class, GuestScriptLog::class]])->daily()->withoutOverlapping(60)->onOneServer();

// Drop terminal operational history (finished tasks, settled moves, resolved drifts, completed batches, finished app runs) after 180 days.
Schedule::command('model:prune', ['--model' => [Task::class, ServerMove::class, ServerDrift::class, ProvisioningBatch::class, BulkOperation::class, AppRun::class]])->daily()->withoutOverlapping(60)->onOneServer();

// The dashboard's live figures; the command skips runs inside the interval of Panel settings (docs/adr/0059).
Schedule::command('nodes:stats')->everyTenSeconds()->withoutOverlapping(2)->onOneServer();

// The devices of extensions (docs/adr/0109 §9): in processes of their own, next to each other, never in the queue.
Artisan::command('modules:hourly', function (Modules $modules, ExtensionProcess $process, ExtensionPackages $packages): int {
    return $modules->runHourly($process, $packages) === 0 ? 0 : 1;
})->purpose('Run the hourly routes of approved modules');

Artisan::command('extensions:collect', function (DeviceReader $reader): int {
    $read = $reader->collect();
    $this->info($read === null ? 'Enough devices are being read already.' : "Devices read: {$read}.");

    return 0;
})->purpose('Read the devices of extensions that are due');
Schedule::command('modules:hourly')->hourly()->onOneServer()->withoutOverlapping(60)->runInBackground();
Schedule::command('extensions:collect')->everyMinute()->when(fn (): bool => ExtensionDevice::query()->where('is_enabled', true)->exists())->onOneServer()->runInBackground();
Schedule::command('model:prune', ['--model' => [ExtensionReading::class, EnergyHour::class]])->daily()->withoutOverlapping(60)->onOneServer();

// What nodes, storages and IPv4 pools hold, once a day kept (docs/adr/0094); the last run of a day counts.
Schedule::command('capacity:record')->everySixHours(20)->withoutOverlapping(10)->onOneServer();
Schedule::command('model:prune', ['--model' => [CapacitySample::class]])->daily()->withoutOverlapping(60)->onOneServer();
Schedule::command('model:prune', ['--model' => [UsageSample::class]])->hourly()->withoutOverlapping(30)->onOneServer();
Schedule::command('model:prune', ['--model' => [UsageViolation::class, UsageRollup::class]])->daily()->withoutOverlapping(60)->onOneServer();

// Scheduled backups in the backup window, and backups of servers terminated longer ago than
// Keep backups of terminated servers (docs/adr/0051 §6).
Schedule::command('backups:schedule')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();
Schedule::command('backups:prune-exports')->everyTenMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('backups:prune')->daily()->withoutOverlapping(60)->onOneServer();

// The error center (docs/adr/0073).
Schedule::command('errors:collect')->everyFiveMinutes()->withoutOverlapping(5)->onOneServer();
Schedule::command('errors:prune')->dailyAt('03:50')->withoutOverlapping(60)->onOneServer();
// Jobs that failed a month ago (docs/adr/0072 §4): System health shows the newer ones.
Schedule::command('queue:prune-failed', ['--hours' => 720])->dailyAt('03:55')->withoutOverlapping(60)->onOneServer();
// The activity log beyond its retention (docs/adr/0067 §5.6).
Schedule::command('audit:prune')->dailyAt('03:40')->withoutOverlapping(60)->onOneServer();

// Scheduled backups of the panel itself (docs/adr/0068 §4).
Schedule::command('panel-backups:schedule')->everyTenMinutes()->withoutOverlapping(120)->onOneServer();

// Follow app installers running inside servers (docs/adr/0015).
Schedule::command('apps:poll')->everyMinute()->withoutOverlapping(10)->onOneServer();

// Live figures of the servers administrators are watching; returns at once when nobody is (docs/adr/0036).
// The lock expires after a minute: a crashed run must not stop them for a day (the default).
Schedule::command('servers:stats')->everyTenSeconds()->withoutOverlapping(1)->onOneServer();

Schedule::call(function (): void {
    ProvisioningBatch::query()
        ->where(function ($query): void {
            $query->where(fn ($query) => $query
                ->whereHas('items', fn ($query) => $query->whereNull('server_id')->whereNull('task_id')->whereNull('error')
                    ->where(fn ($query) => $query->whereNull('retry_at')->orWhere('retry_at', '<=', now())))
                ->whereDoesntHave('items.task', fn ($query) => $query->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])))
                ->orWhereHas('items.task', fn ($query) => $query->where('status', TaskStatus::Queued)->where('created_at', '<=', now()->subMinute()))
                ->orWhereHas('items.task', fn ($query) => $query->where('status', TaskStatus::Running)
                    ->whereRaw('coalesce(heartbeat_at, started_at, created_at) < ?', [now()->subSeconds(RunServerTask::TIMEOUT)]));
        })
        ->eachById(fn (ProvisioningBatch $batch) => AdvanceProvisioningBatch::dispatch($batch->id));
})->name('servers:advance-bulk')->everyTenSeconds()->withoutOverlapping(1)->onOneServer();

// Begin and end the planned maintenance of nodes (docs/adr/0100).
Artisan::command('nodes:maintenance', function (NodeMaintenance $maintenance): void {
    MaintenanceWindow::query()
        ->where('status', MaintenanceWindowStatus::Active)
        ->orWhere(fn ($query) => $query->where('status', MaintenanceWindowStatus::Scheduled)->where('starts_at', '<=', now()))
        ->eachById(function (MaintenanceWindow $window) use ($maintenance): void {
            try {
                $maintenance->advance($window);
            } catch (Throwable $e) {
                report($e); // One node's trouble must not keep the others waiting.
            }
        });
})->purpose('Begin and end the planned maintenance of nodes');
Schedule::command('nodes:maintenance')->everyMinute()->withoutOverlapping(10)->onOneServer();

// See how the servers of bulk operations are doing and start the next ones (docs/adr/0093).
Schedule::call(function (): void {
    BulkOperation::query()->whereNull('finished_at')
        ->where(fn ($query) => $query->where('status', '!=', BulkOperationStatus::Paused)
            ->orWhereHas('items', fn ($query) => $query->whereIn('status', BulkItemStatus::active())))
        ->eachById(fn (BulkOperation $operation) => AdvanceBulkOperation::dispatch($operation->id));
})->name('servers:advance-operations')->everyTenSeconds()->withoutOverlapping(1)->onOneServer();

// Recover template copies whose next queue delivery was lost.
Artisan::command('templates:recheck-copies', function (): void {
    $overdue = TemplateCopy::query()->busy()->where('updated_at', '<=', now()->subMinutes(2));

    $overdue->lazyById()->each(function (TemplateCopy $copy) use ($overdue): void {
        if ((clone $overdue)->whereKey($copy->id)->update(['updated_at' => now()]) === 1) {
            try {
                CopyTemplate::dispatch($copy->id);
            } catch (Throwable $error) {
                report($error);
            }
        }
    });
})->purpose('Redispatch overdue template copies');

Schedule::command('templates:recheck-copies')->everyMinute()->withoutOverlapping(5)->onOneServer();

// Recover lost queue deliveries without racing a newly submitted migration.
Artisan::command('tasks:redispatch', function (): void {
    $overdue = Task::query()
        ->where('dispatch_due_at', '<=', now()->subMinute())
        ->where(function ($query): void {
            $query->where('status', TaskStatus::Queued)
                ->orWhere(fn ($query) => $query->where('status', TaskStatus::Running)->whereColumn('claimed_dispatch', '<', 'dispatch'));
        });

    $overdue->lazyById()->each(function (Task $task) use ($overdue): void {
        // Leave the marker until a worker claims the job. Throttle publication
        // while the broker or its workers are unavailable.
        $reserved = (clone $overdue)->whereKey($task->id)->where('dispatch', $task->dispatch)
            ->update(['dispatch_due_at' => now()->addMinutes(4)]);

        if ($reserved === 1) {
            try {
                RunServerTask::dispatch($task, $task->dispatch);
            } catch (Throwable $error) {
                report($error);
            }
        }
    });
})->purpose('Redispatch overdue server task jobs');

Schedule::command('tasks:redispatch')->everyMinute()->withoutOverlapping(2)->onOneServer();

Artisan::command('moves:recheck', function (): void {
    $moves = ServerMove::query()->where('status', ServerMoveStatus::Failed)
        ->where('settling_at', '<=', now()->subMinute())->withMax('tasks', 'id');
    foreach ($moves->lazyById() as $move) {
        $id = $move->getAttribute('tasks_max_id');
        if ($id !== null) {
            $this->line("Rechecking move {$move->uuid} for VM {$move->source_vmid}.");
            StopMoveMigration::dispatch((int) $id);
        }
    }
})->purpose('Recheck failed moves still waiting for Proxmox');

Schedule::command('moves:recheck')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();

Artisan::command('moves:release {uuid}', function (string $uuid): int {
    $move = ServerMove::query()->where('uuid', $uuid)->first();

    if ($move === null) {
        $this->error("Move {$uuid} was not found.");

        return 1;
    }

    if ($move->status !== ServerMoveStatus::Failed || $move->settling_at === null || $move->migrated_at !== null) {
        $this->error("Move {$uuid} is not a failed move waiting to settle.");

        return 1;
    }

    if ($move->settling_at->greaterThan(now()->subHour())) {
        $this->error("Move {$uuid} has been settling for less than an hour; wait for moves:recheck first.");

        return 1;
    }

    $task = $move->tasks()->latest('id')->first();

    if ($task === null) {
        $this->error("Move {$uuid} has no associated task.");

        return 1;
    }

    if (! $this->confirm("Verified on both clusters that migration stopped and VM {$move->target_vmid} was not copied? Release the target VMID and addresses?")) {
        return 1;
    }

    $released = Cache::lock('settle-move:'.$task->id, 660)->get(fn () => DB::transaction(function () use ($move): bool {
        $locked = ServerMove::query()->lockForUpdate()->findOrFail($move->id);
        if ($locked->settling_at === null || $locked->migrated_at !== null || $locked->status !== ServerMoveStatus::Failed) {
            return false;
        }
        $locked->settled();
        AuditLog::record('server.move_released', null, $locked->server, ['move' => $locked->uuid]);

        return true;
    }));

    if ($released === false) {
        $this->error("Move {$uuid} could not be released: another settlement check is currently running or the move already settled.");

        return 1;
    }

    $this->info("Released target VMID {$move->target_vmid} and reserved addresses for move {$uuid}.");

    return 0;
})->purpose('Release a stale failed move after manually verifying that Proxmox did not copy the VM');

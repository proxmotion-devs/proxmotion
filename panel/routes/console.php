<?php

use App\Enums\TaskStatus;
use App\Jobs\AdvanceProvisioningBatch;
use App\Jobs\RunServerTask;
use App\Models\AppLog;
use App\Models\GuestScriptLog;
use App\Models\IdempotencyKey;
use App\Models\ProvisioningBatch;
use App\Models\UsageRollup;
use App\Models\UsageSample;
use App\Models\UsageViolation;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Schedule;

// Keep nodes, storages, bridges and templates in sync with Proxmox.
// The lock expires: a killed run (a deploy, the OOM killer) must not stop syncs for a day (the default).
Schedule::command('infra:sync')->everyFiveMinutes()->withoutOverlapping(30);

// Drop stored answers of the billing API's idempotent requests after a day (docs/adr/0008).
Schedule::command('model:prune', ['--model' => [IdempotencyKey::class]])->hourly();

// Drop webhook deliveries after 30 days (docs/adr/0013).
Schedule::command('model:prune', ['--model' => [WebhookDelivery::class]])->daily();

// Drop the logs of app scripts and guest scripts after 90 days (docs/adr/0021, 0023).
Schedule::command('model:prune', ['--model' => [AppLog::class, GuestScriptLog::class]])->daily();

// Count traffic and act on traffic quotas and usage limits (docs/adr/0039); samples are kept 48 hours,
// their hours 35 days and days 400 days (docs/adr/0050).
// The dashboard's live figures; the command skips runs inside the interval of Panel settings (docs/adr/0059).
Schedule::command('nodes:stats')->everyTenSeconds()->withoutOverlapping(2);

Schedule::command('usage:collect')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('model:prune', ['--model' => [UsageSample::class]])->hourly();
Schedule::command('model:prune', ['--model' => [UsageViolation::class, UsageRollup::class]])->daily();

// Scheduled backups in the backup window, and backups of servers terminated longer ago than
// Keep backups of terminated servers (docs/adr/0051 §6).
Schedule::command('backups:schedule')->everyTenMinutes()->withoutOverlapping(10);
Schedule::command('backups:prune')->daily();

// Follow app installers running inside servers (docs/adr/0015).
Schedule::command('apps:poll')->everyMinute()->withoutOverlapping(10);

// Live figures of the servers administrators are watching; returns at once when nobody is (docs/adr/0036).
// The lock expires after a minute: a crashed run must not stop them for a day (the default).
Schedule::command('servers:stats')->everyTenSeconds()->withoutOverlapping(1);

Schedule::call(function (): void {
    ProvisioningBatch::query()
        ->where(function ($query): void {
            $query->where(fn ($query) => $query
                ->whereHas('items', fn ($query) => $query->whereNull('server_id')->whereNull('task_id')->whereNull('error')
                    ->where(fn ($query) => $query->whereNull('retry_at')->orWhere('retry_at', '<=', now())))
                ->whereDoesntHave('items.task', fn ($query) => $query->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])))
                ->orWhereHas('items.task', fn ($query) => $query->where('status', TaskStatus::Queued)->where('created_at', '<=', now()->subMinute()))
                ->orWhereHas('items.task', fn ($query) => $query->where('status', TaskStatus::Running)
                    ->where('heartbeat_at', '<', now()->subSeconds(RunServerTask::TIMEOUT)));
        })
        ->eachById(fn (ProvisioningBatch $batch) => AdvanceProvisioningBatch::dispatch($batch->id));
})->name('servers:advance-bulk')->everyTenSeconds()->onOneServer();

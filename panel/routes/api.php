<?php

use App\Http\Controllers\Api\V1\AppController;
use App\Http\Controllers\Api\V1\AppEntitlementController;
use App\Http\Controllers\Api\V1\BackupController;
use App\Http\Controllers\Api\V1\BackupTransferController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\FirewallController;
use App\Http\Controllers\Api\V1\ModuleReportController;
use App\Http\Controllers\Api\V1\ServerConsoleController;
use App\Http\Controllers\Api\V1\ServerController;
use App\Http\Controllers\Api\V1\ServerPasswordController;
use App\Http\Controllers\Api\V1\ServerRdnsController;
use App\Http\Controllers\Api\V1\ServerUsageController;
use App\Http\Controllers\Api\V1\SnapshotController;
use App\Http\Controllers\Api\V1\SshKeyController;
use App\Http\Controllers\Api\V1\StatusController;
use App\Http\Controllers\Api\V1\TaskController;
use Illuminate\Support\Facades\Route;

/*
| Billing API v1 (docs/adr/0008, docs/api/openapi.yaml), prefix /api/v1.
| Never make breaking changes here: add fields and endpoints instead.
*/

Route::middleware('api.scope:catalog:read')->group(function (): void {
    Route::get('packages', [CatalogController::class, 'packages'])->name('packages.index');
    Route::get('locations', [CatalogController::class, 'locations'])->name('locations.index');
    Route::get('os-templates', [CatalogController::class, 'osTemplates'])->name('os-templates.index');
    Route::get('apps', [AppController::class, 'index'])->name('apps.index');
    Route::get('firewall-rulesets', [CatalogController::class, 'firewallRulesets'])->name('firewall-rulesets.index');
});

Route::middleware('api.scope:servers:read')->group(function (): void {
    Route::get('modules/{extension}/{report}/servers/{server}', ModuleReportController::class)
        ->middleware(['api.scope:modules:read', 'throttle:30,1'])->name('modules.report');
    Route::get('status', StatusController::class)->name('status');
    Route::get('servers', [ServerController::class, 'index'])->name('servers.index');
    Route::get('servers/{server}', [ServerController::class, 'show'])->name('servers.show');
    Route::get('tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
    Route::get('servers/{server}/apps', [AppController::class, 'installations'])->name('servers.apps.index');
    Route::get('servers/{server}/apps/{installation}', [AppController::class, 'show'])->name('servers.apps.show');
    Route::get('servers/{server}/apps/{installation}/runs', [AppController::class, 'runs'])->name('servers.apps.runs.index');
    Route::get('servers/{server}/apps/{installation}/runs/{run}', [AppController::class, 'run'])->name('servers.apps.runs.show');
    Route::get('servers/{server}/app-entitlements', [AppEntitlementController::class, 'index'])->name('servers.app-entitlements.index');
    Route::get('servers/{server}/firewall', [FirewallController::class, 'show'])->name('servers.firewall.show');
    Route::get('servers/{server}/ssh-keys', [SshKeyController::class, 'show'])->name('servers.ssh-keys.show');
    Route::get('servers/{server}/usage', ServerUsageController::class)->name('servers.usage');
    Route::get('servers/{server}/snapshots', [SnapshotController::class, 'index'])->name('servers.snapshots.index');
    Route::get('servers/{server}/backups/{backup}/exports', [BackupTransferController::class, 'index'])->name('servers.backups.exports.index');
    Route::get('servers/{server}/backups', [BackupController::class, 'index'])->name('servers.backups.index');
});

Route::get('servers/{server}/password', [ServerPasswordController::class, 'show'])
    ->middleware('api.scope:servers:secrets')->name('servers.password.show');

// Billing lifecycle and cancellations stay available during customer maintenance (ADR 0078).
Route::middleware(['api.scope:servers:write', 'api.idempotent'])->group(function (): void {
    Route::post('servers', [ServerController::class, 'store'])->name('servers.store');
    Route::delete('servers/{server}', [ServerController::class, 'destroy'])->name('servers.destroy');
    Route::post('servers/{server}/suspend', [ServerController::class, 'suspend'])->name('servers.suspend');
    Route::post('servers/{server}/unsuspend', [ServerController::class, 'unsuspend'])->name('servers.unsuspend');
    Route::post('servers/{server}/package', [ServerController::class, 'changeResources'])->name('servers.package');
    Route::post('servers/{server}/apps/{installation}/cancel', [AppController::class, 'cancel'])->name('servers.apps.cancel');
    Route::post('servers/{server}/apps/{installation}/runs/{run}/cancel', [AppController::class, 'cancelRun'])->name('servers.apps.runs.cancel');
    Route::post('servers/{server}/app-entitlements', [AppEntitlementController::class, 'store'])->name('servers.app-entitlements.store');
    Route::delete('servers/{server}/app-entitlements/{app}', [AppEntitlementController::class, 'destroy'])->where('app', '[a-z0-9][a-z0-9-]{0,49}')->name('servers.app-entitlements.destroy');
});

// Check customer operations after billing isolation and before claiming or replaying a key.
Route::middleware('api.customer')->group(function (): void {
    Route::middleware(['api.scope:servers:write', 'api.idempotent'])->group(function (): void {
        Route::post('servers/{server}/power', [ServerController::class, 'power'])->name('servers.power');
        Route::post('servers/{server}/reinstall', [ServerController::class, 'reinstall'])->name('servers.reinstall');
        Route::post('servers/{server}/primary-address', [ServerController::class, 'primaryAddress'])->name('servers.primary-address');
        Route::post('servers/{server}/hostname', [ServerController::class, 'hostname'])->name('servers.hostname');
        Route::post('servers/{server}/password', [ServerPasswordController::class, 'reset'])->name('servers.password.reset');
        Route::post('servers/{server}/rdns', ServerRdnsController::class)->name('servers.rdns');
        Route::put('servers/{server}/firewall', [FirewallController::class, 'update'])->name('servers.firewall.update');
        Route::post('servers/{server}/firewall/ruleset', [FirewallController::class, 'ruleset'])->name('servers.firewall.ruleset');
        Route::put('servers/{server}/ssh-keys', [SshKeyController::class, 'update'])->name('servers.ssh-keys.update');
        // Snapshots (docs/adr/0051).
        Route::post('servers/{server}/snapshots', [SnapshotController::class, 'store'])->name('servers.snapshots.store');
        Route::post('servers/{server}/snapshots/{snapshot}/rollback', [SnapshotController::class, 'rollback'])->name('servers.snapshots.rollback');
        Route::delete('servers/{server}/snapshots/{snapshot}', [SnapshotController::class, 'destroy'])->name('servers.snapshots.destroy');
        // Backups (docs/adr/0051 §4).
        Route::post('servers/{server}/backups/{backup}/exports', [BackupTransferController::class, 'store'])->name('servers.backups.exports.store');
        Route::post('servers/{server}/backups', [BackupController::class, 'store'])->name('servers.backups.store');
        Route::post('servers/{server}/backups/{backup}/restore', [BackupController::class, 'restore'])->name('servers.backups.restore');
        Route::delete('servers/{server}/backups/{backup}', [BackupController::class, 'destroy'])->name('servers.backups.destroy');
        Route::post('servers/{server}/apps', [AppController::class, 'store'])->name('servers.apps.store');
        Route::post('servers/{server}/apps/{installation}/retry', [AppController::class, 'retry'])->name('servers.apps.retry');
        Route::delete('servers/{server}/apps/{installation}', [AppController::class, 'uninstall'])->name('servers.apps.uninstall');
        Route::post('servers/{server}/apps/{installation}/upgrade', [AppController::class, 'upgrade'])->name('servers.apps.upgrade');
        Route::post('servers/{server}/apps/{installation}/actions/{action}', [AppController::class, 'action'])->where('action', '[a-z][a-z0-9_]{0,39}')->name('servers.apps.action');
    });

    Route::middleware('api.scope:servers:secrets')->group(function (): void {
        Route::post('servers/{server}/backups/{backup}/download', [BackupTransferController::class, 'download'])->name('servers.backups.download');
        Route::post('servers/{server}/console', ServerConsoleController::class)->name('servers.console');
    });
});

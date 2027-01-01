<?php

declare(strict_types=1);

use App\Domain\Dashboard\Attention;
use App\Domain\Reports\Reports;
use App\Domain\Settings\Branding;
use App\Domain\Settings\Connections;
use App\Domain\Settings\PanelSettings;
use App\Enums\PowerAction;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\AdoptionController;
use App\Http\Controllers\Admin\ApiTokenController;
use App\Http\Controllers\Admin\AppController;
use App\Http\Controllers\Admin\AppEntitlementController;
use App\Http\Controllers\Admin\AppLogController;
use App\Http\Controllers\Admin\AppPackageController;
use App\Http\Controllers\Admin\AppRecipeController;
use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\BackupReaderController;
use App\Http\Controllers\Admin\BackupTargetController;
use App\Http\Controllers\Admin\BackupTransferController;
use App\Http\Controllers\Admin\BillingSystemController;
use App\Http\Controllers\Admin\BrandingImageController;
use App\Http\Controllers\Admin\BrowserErrorController;
use App\Http\Controllers\Admin\BulkOperationController;
use App\Http\Controllers\Admin\BulkTerminateController;
use App\Http\Controllers\Admin\CephController;
use App\Http\Controllers\Admin\ClusterController;
use App\Http\Controllers\Admin\ConnectionController;
use App\Http\Controllers\Admin\ContainerTemplateController;
use App\Http\Controllers\Admin\CustomerMaintenanceController;
use App\Http\Controllers\Admin\CustomScriptController;
use App\Http\Controllers\Admin\DashboardAttentionController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DnsProviderController;
use App\Http\Controllers\Admin\DriftController;
use App\Http\Controllers\Admin\EnergyController;
use App\Http\Controllers\Admin\ErrorController;
use App\Http\Controllers\Admin\ExtensionController;
use App\Http\Controllers\Admin\ExtensionDeviceController;
use App\Http\Controllers\Admin\FailedJobController;
use App\Http\Controllers\Admin\FirewallRulesetController;
use App\Http\Controllers\Admin\GlobalSearchController;
use App\Http\Controllers\Admin\GoogleSignInController;
use App\Http\Controllers\Admin\GuestScriptController;
use App\Http\Controllers\Admin\HelpController;
use App\Http\Controllers\Admin\InternalNoteController;
use App\Http\Controllers\Admin\IpAddressController;
use App\Http\Controllers\Admin\IpPoolController;
use App\Http\Controllers\Admin\IpPoolRdnsController;
use App\Http\Controllers\Admin\LocationController;
use App\Http\Controllers\Admin\MaintenanceWindowController;
use App\Http\Controllers\Admin\ModuleController;
use App\Http\Controllers\Admin\NetworkStorageController;
use App\Http\Controllers\Admin\NodeController;
use App\Http\Controllers\Admin\NodeDiskController;
use App\Http\Controllers\Admin\NodePoolController;
use App\Http\Controllers\Admin\NodeUpdateController;
use App\Http\Controllers\Admin\NoticeController;
use App\Http\Controllers\Admin\OperatingSystemController;
use App\Http\Controllers\Admin\OsTemplateController;
use App\Http\Controllers\Admin\PackageController;
use App\Http\Controllers\Admin\PanelBackupController;
use App\Http\Controllers\Admin\PanelSettingsController;
use App\Http\Controllers\Admin\PlacementGroupController;
use App\Http\Controllers\Admin\ProvisioningBatchController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SanController;
use App\Http\Controllers\Admin\ServerBackupController;
use App\Http\Controllers\Admin\ServerController;
use App\Http\Controllers\Admin\ServerFirewallController;
use App\Http\Controllers\Admin\ServerMoveController;
use App\Http\Controllers\Admin\ServerReinstallLimitController;
use App\Http\Controllers\Admin\ServerSearchController;
use App\Http\Controllers\Admin\ServerSnapshotController;
use App\Http\Controllers\Admin\ServerSshKeyController;
use App\Http\Controllers\Admin\ServerStatsController;
use App\Http\Controllers\Admin\ServerUsageController;
use App\Http\Controllers\Admin\StorageController;
use App\Http\Controllers\Admin\SystemHealthController;
use App\Http\Controllers\Admin\TaskController;
use App\Http\Controllers\Admin\TemplateCopyController;
use App\Http\Controllers\Admin\ThemeController;
use App\Http\Controllers\Admin\UpdateController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WebhookEndpointController;
use App\Http\Controllers\ConsoleController;
use App\Http\Controllers\RdnsController;
use Illuminate\Routing\RedirectController;
use Illuminate\Support\Facades\Route;

/*
| Admin routes. Loaded from routes/web.php inside the `admin.` group
| (auth, verified, 2fa).
*/

Route::get('/', DashboardController::class)->name('dashboard');
Route::post('dashboard/attention/{item}', [DashboardAttentionController::class, 'store'])->name('dashboard.attention.dismiss')
    ->whereIn('item', Attention::ITEMS);
Route::delete('dashboard/attention/{item}', [DashboardAttentionController::class, 'destroy'])->name('dashboard.attention.restore')
    ->whereIn('item', Attention::ITEMS);
Route::get('help', HelpController::class)->name('help');
Route::middleware('can:manage-themes')->group(function () {
    Route::get('themes', [ThemeController::class, 'index'])->name('themes.index');
    Route::post('themes', [ThemeController::class, 'store'])->middleware('throttle:30,1')->name('themes.store');
});
// Energy and cost (docs/adr/0110).
Route::get('energy', [EnergyController::class, 'index'])->name('energy.index');
Route::put('energy/devices/{device}', [EnergyController::class, 'source'])->name('energy.source');
Route::post('energy/tariffs', [EnergyController::class, 'store'])->name('energy.store');
Route::put('energy/tariffs/{tariff}', [EnergyController::class, 'update'])->name('energy.update');
Route::delete('energy/tariffs/{tariff}', [EnergyController::class, 'destroy'])->name('energy.destroy');

Route::prefix('modules/{extension}')->name('modules.')->group(function (): void {
    Route::get('-/frame/{page}', [ModuleController::class, 'frame'])->name('frame');
    Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], '-/api/{path}', [ModuleController::class, 'call'])
        ->where('path', '.*')->middleware('throttle:60,1,modules')->name('call');
    Route::get('{path?}', [ModuleController::class, 'show'])->where('path', '.*')->name('show');
});

// Extensions that read devices (docs/adr/0109).
Route::get('devices', [ExtensionDeviceController::class, 'inventory'])->name('devices.index');
Route::get('extensions', [ExtensionController::class, 'index'])->name('extensions.index');
Route::middleware(['throttle:30,1', 'password.confirm'])->group(function (): void {
    Route::get('unlock-extensions', [ExtensionController::class, 'unlock'])->name('extensions.unlock');
    Route::post('extensions/inspect', [ExtensionController::class, 'inspect'])->name('extensions.inspect');
    Route::post('extensions', [ExtensionController::class, 'store'])->name('extensions.store');
    Route::put('extension-publishers/{publisher}', [ExtensionController::class, 'publisher'])->name('extensions.publisher');
    Route::post('extensions/{extension}/repair', [ExtensionController::class, 'repair'])->name('extensions.repair');
    Route::post('extensions/{extension}/rollback', [ExtensionController::class, 'rollback'])->name('extensions.rollback');
    Route::put('extensions/{extension}/scope', [ExtensionController::class, 'scope'])->name('extensions.scope');
    Route::put('extensions/{extension}/state', [ExtensionController::class, 'state'])->name('extensions.state');
    Route::delete('extensions/{extension}', [ExtensionController::class, 'destroy'])->name('extensions.destroy');
    Route::delete('extensions/{extension}/history', [ExtensionController::class, 'destroyHistory'])->name('extensions.history.destroy');
    Route::post('extensions/{extension}/certificate', [ExtensionDeviceController::class, 'certificate'])->name('extensions.certificate');
    Route::post('extensions/{extension}/devices', [ExtensionDeviceController::class, 'store'])->name('extensions.devices.store');
    Route::put('extensions/{extension}/devices/{device}', [ExtensionDeviceController::class, 'update'])->scopeBindings()->name('extensions.devices.update');
    Route::delete('extensions/{extension}/devices/{device}', [ExtensionDeviceController::class, 'destroy'])->scopeBindings()->name('extensions.devices.destroy');
});
Route::post('extension-catalog', [ExtensionController::class, 'refresh'])->middleware('throttle:6,1')->name('extensions.catalog');
Route::get('extensions/{extension}', [ExtensionDeviceController::class, 'index'])->name('extensions.show');
Route::scopeBindings()->group(function (): void {
    Route::get('extensions/{extension}/devices/{device}', [ExtensionDeviceController::class, 'show'])->name('extensions.devices.show');
    Route::get('extensions/{extension}/devices/{device}/readings', [ExtensionDeviceController::class, 'readings'])->name('extensions.devices.readings');
    Route::put('extensions/{extension}/devices/{device}/limits', [ExtensionDeviceController::class, 'limits'])->name('extensions.devices.limits');
    Route::put('extensions/{extension}/devices/{device}/storages', [ExtensionDeviceController::class, 'storages'])->name('extensions.devices.storages');
    Route::post('extensions/{extension}/devices/{device}/read', [ExtensionDeviceController::class, 'read'])->middleware('throttle:30,1')->name('extensions.devices.read');
});
Route::get('system-health', SystemHealthController::class)->name('system-health');
Route::delete('system-health/failed-jobs/{key}', [FailedJobController::class, 'destroy'])->name('system-health.failed-jobs.destroy');
// The error center (docs/adr/0073).
Route::get('errors', [ErrorController::class, 'index'])->name('errors.index');
Route::post('errors/browser', BrowserErrorController::class)->middleware('throttle:browser-errors')->name('errors.browser');
Route::get('errors/{errorGroup}', [ErrorController::class, 'show'])->name('errors.show');
Route::post('errors/{errorGroup}/check', [ErrorController::class, 'check'])->middleware('throttle:6,1')->name('errors.check');
Route::post('errors/{errorGroup}/resolve', [ErrorController::class, 'resolve'])->name('errors.resolve');
Route::delete('errors/{errorGroup}/resolve', [ErrorController::class, 'reopen'])->name('errors.reopen');
Route::get('updates', [UpdateController::class, 'index'])->name('updates.index');
Route::post('updates/install', [UpdateController::class, 'install'])->middleware('throttle:4,1')->name('updates.install');
// Backups of the panel itself (docs/adr/0068 §6).
Route::get('panel-backups', [PanelBackupController::class, 'index'])->name('panel-backups.index');
Route::post('panel-backups', [PanelBackupController::class, 'store'])->middleware('throttle:6,1')->name('panel-backups.store');
Route::post('panel-backups/{panelBackup}/verify', [PanelBackupController::class, 'verify'])->middleware('throttle:6,1')->name('panel-backups.verify');
Route::post('panel-backups/{panelBackup}/email', [PanelBackupController::class, 'email'])
    ->middleware(['throttle:6,1', 'password.confirm'])->name('panel-backups.email');
Route::post('panel-backups/{panelBackup}/test', [PanelBackupController::class, 'test'])->middleware('throttle:6,1')->name('panel-backups.test');
Route::get('panel-backups/{panelBackup}/download', [PanelBackupController::class, 'download'])
    ->middleware(['throttle:10,1', 'password.confirm'])->name('panel-backups.download');
Route::get('panel-backups/{panelBackup}/file', [PanelBackupController::class, 'file'])
    ->middleware(['signed', 'throttle:10,1'])->name('panel-backups.file');
Route::get('panel-backups/{panelBackup}/restore', [PanelBackupController::class, 'preview'])
    ->middleware('password.confirm')->name('panel-backups.preview');
Route::post('panel-backups/{panelBackup}/restore', [PanelBackupController::class, 'restore'])
    ->middleware(['throttle:3,1', 'password.confirm'])->name('panel-backups.restore');
Route::delete('panel-backups/{panelBackup}', [PanelBackupController::class, 'destroy'])->name('panel-backups.destroy');
Route::post('updates/check', [UpdateController::class, 'check'])->middleware('throttle:4,1')->name('updates.check');

Route::put('customer-maintenance', CustomerMaintenanceController::class)->name('maintenance.update');
Route::get('settings', [PanelSettingsController::class, 'index'])->name('settings.index');
Route::post('settings/notifications/test', [PanelSettingsController::class, 'test'])->name('settings.test-email')
    ->middleware('throttle:3,1');
foreach (PanelSettings::MOVED as $old => $page) {
    Route::get("settings/{$old}", RedirectController::class)->defaults('destination', "/admin/settings/{$page}")->defaults('status', 302)->name("settings.moved.{$old}");
}
Route::middleware('password.confirm')->prefix('settings/google')->name('settings.google.')->group(function (): void {
    Route::post('start', [GoogleSignInController::class, 'start'])->middleware('throttle:5,1')->name('start');
    Route::post('check', [GoogleSignInController::class, 'check'])->middleware('throttle:30,1')->name('check');
});
// The mail server and the remote targets of panel backups (docs/adr/0081), Owners only.
Route::middleware('password.confirm')->prefix('settings/connections/{connection}')->name('settings.connections.')->whereIn('connection', array_keys(Connections::FIELDS))->group(function (): void {
    Route::get('/', [ConnectionController::class, 'edit'])->name('edit');
    Route::put('/', [ConnectionController::class, 'update'])->middleware('throttle:20,1')->name('update');
    Route::delete('/', [ConnectionController::class, 'destroy'])->name('destroy');
    Route::post('test', [ConnectionController::class, 'test'])->middleware('throttle:10,1')->name('test');
});
Route::get('settings/{category}', [PanelSettingsController::class, 'edit'])->name('settings.edit')
    ->whereIn('category', array_keys(PanelSettings::CATEGORIES));
Route::put('settings/{category}', [PanelSettingsController::class, 'update'])->name('settings.update')
    ->whereIn('category', array_keys(PanelSettings::CATEGORIES));
// Logo and favicon (docs/adr/0053).
Route::post('settings/branding/images/{image}', [BrandingImageController::class, 'store'])->name('settings.branding.store')
    ->whereIn('image', array_keys(Branding::IMAGES))->middleware('throttle:20,1');
Route::delete('settings/branding/images/{image}', [BrandingImageController::class, 'destroy'])->name('settings.branding.destroy')
    ->whereIn('image', array_keys(Branding::IMAGES));

// Reports (docs/adr/0046): each table also as CSV.
Route::get('notifications', [NoticeController::class, 'index'])->name('notices.index');
Route::post('notifications/acknowledge', [NoticeController::class, 'acknowledge'])->name('notices.acknowledge');
Route::get('activity', [ActivityLogController::class, 'index'])->name('activity.index');
Route::get('activity/export.csv', [ActivityLogController::class, 'export'])->name('activity.export');
Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
Route::get('reports/{report}', [ReportController::class, 'show'])->name('reports.show')
    ->whereIn('report', array_keys(Reports::PAGES));
Route::get('reports/{report}/{table}.csv', [ReportController::class, 'csv'])->name('reports.csv')
    ->whereIn('report', array_keys(Reports::PAGES))
    ->where('table', '[a-z_]+');

Route::get('drifts', [DriftController::class, 'index'])->name('drifts.index');
Route::post('drifts/{drift}/accept', [DriftController::class, 'accept'])->name('drifts.accept');
Route::post('drifts/{drift}/mark-error', [DriftController::class, 'markError'])->name('drifts.mark-error');
Route::post('drifts/{drift}/apply-power', [DriftController::class, 'applyPower'])->name('drifts.apply-power');
Route::post('drifts/{drift}/dismiss', [DriftController::class, 'dismiss'])->name('drifts.dismiss');
Route::post('drifts/{drift}/restore', [DriftController::class, 'restore'])->name('drifts.restore');

Route::resource('locations', LocationController::class)->only(['index', 'store', 'update', 'destroy']);

Route::resource('clusters', ClusterController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
Route::post('clusters/{cluster}/sync', [ClusterController::class, 'sync'])->name('clusters.sync');
Route::post('clusters/{cluster}/permissions', [ClusterController::class, 'checkPermissions'])->name('clusters.permissions');
// The token servers from other clusters are moved in with (docs/adr/0037 §5).
Route::put('clusters/{cluster}/incoming', [ClusterController::class, 'updateIncoming'])->middleware('throttle:10,1')->name('clusters.incoming');
Route::post('clusters/{cluster}/incoming/permissions', [ClusterController::class, 'checkIncomingPermissions'])->name('clusters.incoming.permissions');
Route::put('clusters/{cluster}/overcommit', [ClusterController::class, 'updateOvercommit'])->name('clusters.overcommit');
Route::post('proxmox-templates/{proxmoxTemplate}/copies', [TemplateCopyController::class, 'store'])->middleware('throttle:10,1')->name('proxmox-templates.copies.store');
Route::post('template-copies/{templateCopy}/abandon', [TemplateCopyController::class, 'abandon'])->middleware('throttle:10,1')->name('template-copies.abandon');
// Pending updates of the nodes, listed only (docs/adr/0099).
Route::get('node-updates', [NodeUpdateController::class, 'index'])->name('node-updates.index');
Route::post('node-updates/read', [NodeUpdateController::class, 'read'])->middleware('throttle:6,1')->name('node-updates.read');
// Planned maintenance of nodes (docs/adr/0100).
Route::get('maintenance-windows', [MaintenanceWindowController::class, 'index'])->name('maintenance-windows.index');
Route::post('maintenance-windows', [MaintenanceWindowController::class, 'store'])->name('maintenance-windows.store');
Route::post('maintenance-windows/{window}/finish', [MaintenanceWindowController::class, 'finish'])->name('maintenance-windows.finish');
Route::delete('maintenance-windows/{window}', [MaintenanceWindowController::class, 'destroy'])->name('maintenance-windows.destroy');
Route::get('nodes/{node}', [NodeController::class, 'show'])->name('nodes.show');
Route::patch('nodes/{node}', [NodeController::class, 'update'])->name('nodes.update');
Route::post('nodes/{node}/evacuate', [NodeController::class, 'evacuate'])->name('nodes.evacuate');
Route::get('nodes/{node}/container-templates', [NodeController::class, 'containerTemplates'])->middleware('throttle:30,1')->name('nodes.container-templates');
Route::delete('nodes/{node}', [NodeController::class, 'destroy'])->name('nodes.destroy');
Route::get('backup-targets', [BackupTargetController::class, 'index'])->name('backup-targets.index');
Route::post('backup-targets', [BackupTargetController::class, 'store'])->name('backup-targets.store');
Route::patch('backup-targets/{target}', [BackupTargetController::class, 'update'])->name('backup-targets.update');
Route::patch('storages/{storage}/reader', [BackupReaderController::class, 'update'])->name('storages.reader');
Route::post('storages/{storage}/test-reader', [BackupReaderController::class, 'test'])->middleware('throttle:5,1')->name('storages.test-reader');
Route::post('servers/{server}/backups/{backup}/exports', [BackupTransferController::class, 'store'])->middleware('can:manageQemu,server')->name('servers.backups.export-copy');
Route::post('servers/{server}/backups/{backup}/download', [BackupTransferController::class, 'store'])->middleware('can:manageQemu,server')->name('servers.backups.download');
Route::patch('storages/{storage}', [StorageController::class, 'update'])->name('storages.update');
Route::get('node-disks', [NodeDiskController::class, 'index'])->name('node-disks.index');
Route::delete('node-disks/{disk}', [NodeDiskController::class, 'destroy'])->name('node-disks.destroy');
Route::get('network-storages', [NetworkStorageController::class, 'index'])->name('network-storages.index');
Route::delete('network-storages/{networkStorage}', [NetworkStorageController::class, 'destroy'])->name('network-storages.destroy');
Route::get('backup-jobs', [BackupController::class, 'jobs'])->name('backup-jobs.index');
Route::get('server-backups', [BackupController::class, 'index'])->name('server-backups.index');
Route::get('storage', [StorageController::class, 'index'])->name('storage.index');
Route::get('storage-capabilities', [BackupController::class, 'capabilities'])->name('storage-capabilities.index');
Route::get('ceph', [CephController::class, 'index'])->name('ceph.index');
Route::get('san', [SanController::class, 'index'])->name('san.index');
Route::delete('san/{lun}', [SanController::class, 'destroy'])->name('san.destroy');
Route::get('node-pools', [NodePoolController::class, 'index'])->name('node-pools.index');
Route::delete('node-pools/{pool}', [NodePoolController::class, 'destroy'])->name('node-pools.destroy');

Route::resource('ip-pools', IpPoolController::class)->only(['index', 'store', 'show', 'update', 'destroy'])
    ->parameters(['ip-pools' => 'ipPool']);
Route::get('ip-pools/{ipPool}/rdns.csv', [IpPoolRdnsController::class, 'export'])->name('ip-pools.rdns-export');
Route::post('ip-pools/{ipPool}/rdns/mark-applied', [IpPoolRdnsController::class, 'markApplied'])->name('ip-pools.rdns-mark-applied');
Route::resource('dns-providers', DnsProviderController::class)->only(['index', 'store', 'update', 'destroy'])
    ->parameters(['dns-providers' => 'dnsProvider']);
Route::post('dns-providers/{dnsProvider}/test', [DnsProviderController::class, 'test'])->middleware('throttle:10,1')->name('dns-providers.test');
Route::post('ip-pools/{ipPool}/addresses', [IpAddressController::class, 'store'])->name('ip-addresses.store');
Route::post('ip-pools/{ipPool}/addresses/bulk', [IpAddressController::class, 'bulk'])->name('ip-addresses.bulk');
Route::post('ip-pools/{ipPool}/addresses/keep-only', [IpAddressController::class, 'keepOnly'])->name('ip-addresses.keep-only');
Route::patch('ip-addresses/{ipAddress}', [IpAddressController::class, 'update'])->name('ip-addresses.update');
Route::delete('ip-addresses/{ipAddress}', [IpAddressController::class, 'destroy'])->name('ip-addresses.destroy');

// The operating systems and versions OS templates are of (docs/adr/0026).
Route::post('operating-systems', [OperatingSystemController::class, 'store'])->name('operating-systems.store');
Route::put('operating-systems/{operatingSystem}', [OperatingSystemController::class, 'update'])->name('operating-systems.update');
Route::delete('operating-systems/{operatingSystem}', [OperatingSystemController::class, 'destroy'])->name('operating-systems.destroy');
Route::post('operating-systems/{operatingSystem}/versions', [OperatingSystemController::class, 'storeVersion'])->name('operating-systems.versions.store');
Route::delete('operating-systems/{operatingSystem}/versions/{version}', [OperatingSystemController::class, 'destroyVersion'])->scopeBindings()->name('operating-systems.versions.destroy');

Route::resource('os-templates', OsTemplateController::class)->only(['index', 'store', 'update', 'destroy'])
    ->parameters(['os-templates' => 'osTemplate']);
Route::resource('container-templates', ContainerTemplateController::class)->only(['store', 'update', 'destroy'])
    ->parameters(['container-templates' => 'containerTemplate']);
Route::get('os-templates/{osTemplate}/os-release', [OsTemplateController::class, 'osRelease'])->middleware('throttle:20,1')->name('os-templates.os-release');
Route::get('os-templates/{osTemplate}/scripts', [GuestScriptController::class, 'index'])->name('os-templates.scripts');
Route::put('os-templates/{osTemplate}/scripts/{event}', [GuestScriptController::class, 'update'])->name('os-templates.scripts.update');
Route::delete('os-templates/{osTemplate}/scripts/{event}', [GuestScriptController::class, 'destroy'])->name('os-templates.scripts.destroy');
Route::post('os-templates/{osTemplate}/scripts/{event}/publish', [GuestScriptController::class, 'publish'])->name('os-templates.scripts.publish');
Route::delete('os-templates/{osTemplate}/scripts/{event}/draft', [GuestScriptController::class, 'discard'])->name('os-templates.scripts.discard');
Route::post('os-templates/{osTemplate}/scripts/{event}/run', [GuestScriptController::class, 'run'])->middleware('throttle:10,1')->name('os-templates.scripts.run');
Route::get('guest-script-logs/{guestScriptLog}', [GuestScriptController::class, 'log'])->name('guest-script-logs.show');
// Administrators' own scripts, run by hand or at events (docs/adr/0043).
Route::scopeBindings()->group(function () {
    Route::post('os-templates/{osTemplate}/custom-scripts', [CustomScriptController::class, 'store'])->name('os-templates.custom-scripts.store');
    Route::patch('os-templates/{osTemplate}/custom-scripts/{customScript}', [CustomScriptController::class, 'update'])->name('os-templates.custom-scripts.update');
    Route::delete('os-templates/{osTemplate}/custom-scripts/{customScript}', [CustomScriptController::class, 'destroy'])->name('os-templates.custom-scripts.destroy');
    Route::put('os-templates/{osTemplate}/custom-scripts/{customScript}/draft', [CustomScriptController::class, 'saveDraft'])->name('os-templates.custom-scripts.draft');
    Route::delete('os-templates/{osTemplate}/custom-scripts/{customScript}/draft', [CustomScriptController::class, 'discard'])->name('os-templates.custom-scripts.discard');
    Route::post('os-templates/{osTemplate}/custom-scripts/{customScript}/publish', [CustomScriptController::class, 'publish'])->name('os-templates.custom-scripts.publish');
    Route::post('os-templates/{osTemplate}/custom-scripts/{customScript}/move', [CustomScriptController::class, 'move'])->name('os-templates.custom-scripts.move');
    Route::post('os-templates/{osTemplate}/custom-scripts/{customScript}/run', [CustomScriptController::class, 'run'])->middleware('throttle:10,1')->name('os-templates.custom-scripts.run');
});

Route::resource('packages', PackageController::class)->only(['index', 'store', 'update', 'destroy']);
Route::resource('placement-groups', PlacementGroupController::class)->only(['index', 'store', 'update', 'destroy'])
    ->parameters(['placement-groups' => 'placementGroup']);
// docs/adr/0035 §3
Route::resource('firewall-rulesets', FirewallRulesetController::class)->only(['index', 'store', 'update', 'destroy'])
    ->parameters(['firewall-rulesets' => 'firewallRuleset']);

Route::get('apps', [AppController::class, 'index'])->name('apps.index');
// App packages (docs/adr/0042): upload a .proxapp, look at what it changes, install it.
Route::post('apps/packages', [AppPackageController::class, 'store'])->middleware('throttle:20,1')->name('apps.packages.store');
Route::get('apps/packages/{package}', [AppPackageController::class, 'show'])->whereUuid('package')->name('apps.packages.show');
Route::post('apps/packages/{package}', [AppPackageController::class, 'install'])->whereUuid('package')->middleware('throttle:20,1')->name('apps.packages.install');
Route::delete('apps/{appRecipe}/package', [AppPackageController::class, 'remove'])->middleware('throttle:20,1')->name('apps.packages.remove');
Route::patch('apps/{appRecipe}', [AppController::class, 'update'])->name('apps.update');
Route::put('apps/{appRecipe}/systems', [AppController::class, 'systems'])->name('apps.systems');
// Recipe editor (docs/adr/0018).
Route::post('apps', [AppRecipeController::class, 'store'])->name('apps.store');
Route::post('apps/import', [AppRecipeController::class, 'import'])->middleware('throttle:20,1')->name('apps.import');
Route::get('apps/{appRecipe}/edit', [AppRecipeController::class, 'edit'])->name('apps.edit');
Route::get('apps/{appRecipe}/diff', [AppRecipeController::class, 'diff'])->name('apps.diff');
Route::get('apps/{appRecipe}/export', [AppRecipeController::class, 'export'])->middleware('throttle:30,1')->name('apps.export');
Route::post('apps/{appRecipe}/draft/import', [AppRecipeController::class, 'importDraft'])->middleware('throttle:20,1')->name('apps.draft.import');
Route::post('apps/{appRecipe}/copy', [AppRecipeController::class, 'copy'])->name('apps.copy');
Route::put('apps/{appRecipe}/draft', [AppRecipeController::class, 'saveDraft'])->name('apps.draft.save');
Route::delete('apps/{appRecipe}/draft', [AppRecipeController::class, 'discardDraft'])->name('apps.draft.discard');
Route::post('apps/{appRecipe}/publish', [AppRecipeController::class, 'publish'])->name('apps.publish');
Route::post('apps/{appRecipe}/revert', [AppRecipeController::class, 'revert'])->name('apps.revert');
Route::post('apps/{appRecipe}/trial', [AppRecipeController::class, 'trial'])->middleware('throttle:10,1')->name('apps.trial');
Route::delete('apps/{appRecipe}', [AppRecipeController::class, 'destroy'])->name('apps.destroy');
Route::get('app-logs/{appLog}', [AppLogController::class, 'show'])->middleware('throttle:120,1')->name('app-logs.show');
Route::post('app-installations/{appInstallation}/outputs', [AppController::class, 'outputs'])->middleware('throttle:20,1')->name('app-installations.outputs');
Route::post('app-installations/{appInstallation}/retry', [AppController::class, 'retry'])->middleware('throttle:10,1')->name('app-installations.retry');
Route::post('app-installations/{appInstallation}/cancel', [AppController::class, 'cancel'])->middleware('throttle:10,1')->name('app-installations.cancel');
Route::post('app-runs/{appRun}/cancel', [AppController::class, 'cancelRun'])->middleware('throttle:10,1')->name('app-runs.cancel');
Route::post('app-installations/{appInstallation}/uninstall', [AppController::class, 'uninstall'])->middleware('throttle:10,1')->name('app-installations.uninstall');
Route::post('app-installations/{appInstallation}/upgrade', [AppController::class, 'upgrade'])->middleware('throttle:10,1')->name('app-installations.upgrade');
Route::post('app-installations/{appInstallation}/actions/{action}', [AppController::class, 'action'])->where('action', '[a-z][a-z0-9_]{0,39}')->middleware('throttle:20,1')->name('app-installations.action');

Route::resource('users', UserController::class)->only(['index', 'store', 'update']);
// Account state and sessions of other administrators (docs/adr/0067 §3).
Route::post('users/{user}/disable', [UserController::class, 'disable'])->middleware('throttle:20,1')->name('users.disable');
Route::post('users/{user}/enable', [UserController::class, 'enable'])->middleware('throttle:20,1')->name('users.enable');
Route::delete('users/{user}/two-factor', [UserController::class, 'resetTwoFactor'])->middleware('throttle:20,1')->name('users.two-factor.reset');
Route::delete('users/{user}/sessions', [UserController::class, 'endSessions'])->middleware('throttle:20,1')->name('users.sessions.destroy');
Route::resource('roles', RoleController::class)->only(['store', 'update', 'destroy']);
Route::resource('billing-systems', BillingSystemController::class)->only(['index', 'store', 'update']);
Route::post('billing-systems/{billingSystem}/tokens', [ApiTokenController::class, 'store'])->name('billing-systems.tokens.store');
// Revoking ("destroy") keeps the token for the audit log; it can never be used again.
Route::delete('api-tokens/{apiToken}', [ApiTokenController::class, 'destroy'])->name('api-tokens.destroy');
Route::post('billing-systems/{billingSystem}/webhooks', [WebhookEndpointController::class, 'store'])->name('billing-systems.webhooks.store');
Route::get('webhooks/{webhookEndpoint}', [WebhookEndpointController::class, 'show'])->name('webhooks.show');
Route::put('webhooks/{webhookEndpoint}', [WebhookEndpointController::class, 'update'])->name('webhooks.update');
Route::delete('webhooks/{webhookEndpoint}', [WebhookEndpointController::class, 'destroy'])->name('webhooks.destroy');
Route::post('webhooks/{webhookEndpoint}/secret', [WebhookEndpointController::class, 'secret'])->name('webhooks.secret');
Route::post('webhooks/{webhookEndpoint}/ping', [WebhookEndpointController::class, 'ping'])->name('webhooks.ping');
Route::post('webhook-deliveries/{webhookDelivery}/redeliver', [WebhookEndpointController::class, 'redeliver'])->name('webhook-deliveries.redeliver');

// Adoption routes come before the resource so "adopt" isn't taken for a server UUID.
Route::get('servers/adopt', [AdoptionController::class, 'create'])->name('servers.adopt');
Route::get('servers/bulk/create', [ProvisioningBatchController::class, 'create'])->name('server-batches.create');
Route::post('servers/bulk', [ProvisioningBatchController::class, 'store'])->name('server-batches.store');
Route::get('servers/bulk/preview', [ProvisioningBatchController::class, 'preview'])->name('server-batches.preview');
Route::get('servers/bulk/{batch}', [ProvisioningBatchController::class, 'show'])->name('server-batches.show');
Route::post('servers/bulk/{batch}/items/{position}/retry', [ProvisioningBatchController::class, 'retry'])
    ->whereNumber('position')->name('server-batches.retry');
// Operations on many servers (docs/adr/0093); the controller checks the permission of their kind.
Route::get('servers/operations', [BulkOperationController::class, 'index'])->name('bulk-operations.index');
Route::get('servers/operations/create', [BulkOperationController::class, 'create'])->name('bulk-operations.create');
Route::post('servers/operations', [BulkOperationController::class, 'store'])->middleware('throttle:20,1')->name('bulk-operations.store');
Route::get('servers/operations/{operation}', [BulkOperationController::class, 'show'])->name('bulk-operations.show');
Route::post('servers/operations/{operation}/pause', [BulkOperationController::class, 'pause'])->name('bulk-operations.pause');
Route::post('servers/operations/{operation}/resume', [BulkOperationController::class, 'resume'])->name('bulk-operations.resume');
Route::post('servers/operations/{operation}/cancel', [BulkOperationController::class, 'cancel'])->name('bulk-operations.cancel');
Route::post('servers/operations/{operation}/retry', [BulkOperationController::class, 'retry'])->name('bulk-operations.retry');
Route::post('servers/adopt', [AdoptionController::class, 'store'])->name('servers.adopt.store');
Route::post('servers/bulk-terminate', BulkTerminateController::class)->middleware('throttle:10,1')->name('servers.bulk-terminate');
Route::get('search', GlobalSearchController::class)->middleware('throttle:admin-search')->name('search');
Route::get('servers/search', ServerSearchController::class)->middleware('throttle:admin-search')->name('servers.search');
Route::resource('servers', ServerController::class)->only(['index', 'create', 'store', 'show', 'destroy']);
Route::post('servers/{server}/suspend', [ServerController::class, 'suspend'])->middleware('can:manageQemu,server')->name('servers.suspend');
Route::post('servers/{server}/unsuspend', [ServerController::class, 'unsuspend'])->middleware('can:manageQemu,server')->name('servers.unsuspend');
Route::post('servers/{server}/power/{action}', [ServerController::class, 'power'])->whereIn('action', array_column(PowerAction::cases(), 'value'))->middleware('throttle:20,1')->name('servers.power');
// Live figures of the server page, which also mark it as watched (docs/adr/0036).
Route::get('servers/{server}/stats', ServerStatsController::class)->middleware('throttle:30,1')->name('servers.stats');
// Usage history of the server page's Usage tab (docs/adr/0050).
Route::get('servers/{server}/usage', ServerUsageController::class)->middleware('throttle:60,1')->name('servers.usage');
Route::post('servers/{server}/retry', [ServerController::class, 'retry'])->name('servers.retry');
Route::post('servers/{server}/rebuild', [ServerController::class, 'rebuild'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.rebuild');
Route::post('servers/{server}/verify', [ServerController::class, 'verify'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.verify');
// A manual custom script of the server's OS template (docs/adr/0043).
Route::post('servers/{server}/scripts/{customScript}/run', [CustomScriptController::class, 'runOnServer'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.scripts.run');
Route::put('servers/{server}/firewall', [ServerFirewallController::class, 'update'])->middleware('throttle:20,1')->middleware('can:manageQemu,server')->name('servers.firewall');
Route::post('servers/{server}/firewall/ruleset', [ServerFirewallController::class, 'ruleset'])->middleware('throttle:20,1')->middleware('can:manageQemu,server')->name('servers.firewall.ruleset');
Route::put('servers/{server}/ssh-keys', [ServerSshKeyController::class, 'update'])->middleware('throttle:20,1')->middleware('can:manageQemu,server')->name('servers.ssh-keys');
// The keys really inside the server, read through the guest agent (docs/adr/0049 §11).
Route::get('servers/{server}/ssh-keys/guest', [ServerSshKeyController::class, 'guest'])->middleware('throttle:20,1')->middleware('can:manageQemu,server')->name('servers.ssh-keys.guest');
// Snapshots (docs/adr/0051).
Route::post('servers/{server}/snapshots', [ServerSnapshotController::class, 'store'])->middleware('throttle:20,1')->middleware('can:manageQemu,server')->name('servers.snapshots.store');
Route::post('servers/{server}/snapshots/{snapshot}/rollback', [ServerSnapshotController::class, 'rollback'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.snapshots.rollback');
Route::delete('servers/{server}/snapshots/{snapshot}', [ServerSnapshotController::class, 'destroy'])->middleware('throttle:20,1')->middleware('can:manageQemu,server')->name('servers.snapshots.destroy');
// Backups (docs/adr/0051 §4).
Route::post('servers/{server}/backups', [ServerBackupController::class, 'store'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.backups.store');
Route::post('servers/{server}/backups/{backup}/restore', [ServerBackupController::class, 'restore'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.backups.restore');
Route::delete('servers/{server}/backups/{backup}', [ServerBackupController::class, 'destroy'])->middleware('throttle:20,1')->middleware('can:manageQemu,server')->name('servers.backups.destroy');
Route::put('servers/{server}/backup-schedule', [ServerBackupController::class, 'schedule'])->middleware('can:manageQemu,server')->name('servers.backup-schedule');
Route::post('servers/{server}/anti-spoofing', [ServerController::class, 'enableAntiSpoofing'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.enable-anti-spoofing');
Route::get('tasks', [TaskController::class, 'index'])->name('tasks.index');
Route::post('tasks/{task}/fail', [TaskController::class, 'fail'])->name('tasks.fail');
Route::post('tasks/{task}/cancel', [TaskController::class, 'cancel'])->name('tasks.cancel');
Route::post('servers/{server}/password', [ServerController::class, 'revealPassword'])->middleware('throttle:20,1')->name('servers.password');
Route::post('servers/{server}/rdns', RdnsController::class)->middleware('throttle:30,1')->name('servers.rdns');
Route::post('servers/{server}/reinstall', [ServerController::class, 'reinstall'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.reinstall');
Route::post('servers/{server}/reinstall-container', [ServerController::class, 'reinstallContainer'])->middleware('throttle:10,1')->name('servers.reinstall-container');
Route::post('servers/{server}/resources', [ServerController::class, 'changeResources'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.resources');
Route::post('servers/{server}/addresses', [ServerController::class, 'changeAddresses'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.addresses');
Route::post('servers/{server}/addresses/reapply', [ServerController::class, 'reapplyAddresses'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.reapply-addresses');
Route::post('servers/{server}/hostname', [ServerController::class, 'changeHostname'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.hostname');
Route::post('servers/{server}/reset-password', [ServerController::class, 'resetPassword'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.reset-password');
// Moving servers to other nodes, clusters and locations (docs/adr/0037).
Route::post('servers/{server}/move', [ServerMoveController::class, 'store'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.move');
Route::post('servers/{server}/disk-move', [ServerMoveController::class, 'disk'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.disk-move');
Route::post('servers/{server}/moves/{move}/finish', [ServerMoveController::class, 'finish'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.moves.finish');
Route::put('servers/{server}/test', [AppController::class, 'testServer'])->middleware('can:manageQemu,server')->name('servers.test');
// Violations of traffic quotas and usage limits are recorded but never acted on (docs/adr/0039).
Route::put('servers/{server}/usage-exempt', [ServerController::class, 'usageExempt'])->middleware('can:manageQemu,server')->name('servers.usage-exempt');
Route::post('servers/{server}/limits/reset', [ServerController::class, 'resetLimits'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.limits.reset');
// Staff notes (docs/adr/0091).
Route::post('servers/{server}/notes', [InternalNoteController::class, 'storeForServer'])->middleware('throttle:30,1')->name('servers.notes.store');
Route::post('nodes/{node}/notes', [InternalNoteController::class, 'storeForNode'])->middleware('throttle:30,1')->name('nodes.notes.store');
Route::post('clusters/{cluster}/notes', [InternalNoteController::class, 'storeForCluster'])->middleware('throttle:30,1')->name('clusters.notes.store');
Route::put('notes/{internalNote}', [InternalNoteController::class, 'update'])->middleware('throttle:30,1')->name('notes.update');
Route::delete('notes/{internalNote}', [InternalNoteController::class, 'destroy'])->middleware('throttle:30,1')->name('notes.destroy');
Route::put('servers/{server}/reinstall-limit', [ServerReinstallLimitController::class, 'update'])->middleware('can:manageQemu,server')->name('servers.reinstall-limit');
Route::post('servers/{server}/reinstall-limit/reset', [ServerReinstallLimitController::class, 'reset'])->middleware('can:manageQemu,server')->name('servers.reinstall-limit.reset');
Route::post('servers/{server}/trial-reset', [AppController::class, 'resetTestServer'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.trial-reset');
Route::post('servers/{server}/apps', [AppController::class, 'install'])->middleware('throttle:10,1')->middleware('can:manageQemu,server')->name('servers.apps');
Route::post('servers/{server}/app-entitlements', [AppEntitlementController::class, 'store'])->middleware('throttle:20,1')->middleware('can:manageQemu,server')->name('servers.app-entitlements');
Route::delete('app-entitlements/{appEntitlement}', [AppEntitlementController::class, 'destroy'])->middleware('throttle:20,1')->name('app-entitlements.destroy');
Route::get('servers/{server}/console', ConsoleController::class)->middleware('throttle:20,1')->name('servers.console');
Route::get('servers/{server}/recovery-console', [ConsoleController::class, 'recovery'])
    ->middleware(['throttle:20,1', 'password.confirm'])->name('servers.recovery-console');

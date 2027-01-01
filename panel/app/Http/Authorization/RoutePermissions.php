<?php

declare(strict_types=1);

namespace App\Http\Authorization;

use App\Enums\Permission as P;
use Illuminate\Http\Request;

/**
 * Which permissions each admin route needs (docs/adr/0067 §1.5). A route of
 * the `admin.` group that is missing here is refused: default deny, and
 * RoutePermissionsTest fails until it is added.
 *
 * A route needs one permission, any of a list (`any`), all of a list
 * (`all`), one chosen by its parameters (a resolver), or none beyond being
 * an administrator (ANYONE: the controller filters what it shows).
 */
final class RoutePermissions
{
    public const ANYONE = 'anyone';

    /**
     * @return array<string, P|self::ANYONE|array{any: list<P>}|array{all: list<P>}|\Closure(Request): (P|null)>
     */
    public static function map(): array
    {
        $resources = ['any' => [P::ServersResourcesCpu, P::ServersResourcesMemory, P::ServersResourcesDisk, P::ServersResourcesTraffic, P::ServersResourcesPackage]];
        // The controller asks for the permission of the operation's own kind.
        $bulk = ['any' => [P::ServersPowerStart, P::ServersPowerShutdown, P::ServersPowerReboot, P::ServersMove, P::ServersDiskMove, P::NodesEvacuate]];

        return [
            // Dashboard, search and help
            'admin.dashboard' => self::ANYONE, // the controller sends those without the dashboard elsewhere
            'admin.dashboard.attention.dismiss' => P::DashboardView,
            'admin.dashboard.attention.restore' => P::DashboardView,
            'admin.search' => self::ANYONE,
            'admin.help' => self::ANYONE,

            // Servers
            'admin.servers.index' => P::ServersView,
            'admin.servers.show' => P::ServersView,
            'admin.servers.search' => P::ServersView,
            'admin.servers.stats' => P::ServersView,
            'admin.servers.usage' => P::ServersView,
            'admin.servers.create' => P::ServersCreate,
            'admin.servers.store' => P::ServersCreate,
            'admin.server-batches.create' => P::ServersCreate,
            'admin.server-batches.preview' => P::ServersCreate,
            'admin.server-batches.store' => P::ServersCreate,
            'admin.server-batches.show' => P::ServersCreate,
            'admin.server-batches.retry' => P::ServersCreate,
            'admin.servers.adopt' => P::ServersAdopt,
            'admin.servers.adopt.store' => P::ServersAdopt,
            'admin.servers.destroy' => P::ServersTerminate,
            'admin.servers.bulk-terminate' => P::ServersTerminate,
            'admin.bulk-operations.index' => P::ServersView,
            'admin.bulk-operations.show' => P::ServersView,
            'admin.bulk-operations.create' => $bulk,
            'admin.bulk-operations.store' => $bulk,
            'admin.bulk-operations.pause' => $bulk,
            'admin.bulk-operations.resume' => $bulk,
            'admin.bulk-operations.cancel' => $bulk,
            'admin.bulk-operations.retry' => $bulk,
            'admin.servers.power' => self::power(...),
            'admin.servers.suspend' => P::ServersSuspend,
            'admin.servers.unsuspend' => P::ServersSuspend,
            'admin.servers.reinstall' => P::ServersReinstall,
            'admin.servers.reinstall-container' => P::ServersReinstall,
            'admin.servers.rebuild' => P::ServersRebuild,
            'admin.servers.retry' => P::ServersRetry,
            'admin.servers.console' => P::ServersConsole,
            'admin.servers.recovery-console' => P::ServersConsole,
            'admin.servers.password' => P::ServersPasswordReveal,
            'admin.servers.reset-password' => P::ServersPasswordReset,
            'admin.servers.ssh-keys' => P::ServersSshKeys,
            'admin.servers.ssh-keys.guest' => P::ServersSshKeys,
            'admin.servers.hostname' => P::ServersHostname,
            'admin.servers.resources' => $resources,
            'admin.servers.limits.reset' => ['all' => $resources['any']], // all of them: it sets every resource
            'admin.servers.notes.store' => P::NotesManage,
            'admin.nodes.notes.store' => P::NotesManage,
            'admin.clusters.notes.store' => P::NotesManage,
            'admin.notes.update' => P::NotesManage,
            'admin.notes.destroy' => P::NotesDelete,
            'admin.servers.usage-exempt' => P::ServersLimits,
            'admin.servers.reinstall-limit' => P::ServersLimits,
            'admin.servers.reinstall-limit.reset' => P::ServersLimits,
            'admin.servers.addresses' => P::ServersAddresses,
            'admin.servers.reapply-addresses' => P::ServersAddresses,
            'admin.servers.enable-anti-spoofing' => P::ServersAddresses,
            'admin.servers.rdns' => P::ServersRdns,
            'admin.servers.firewall' => P::ServersFirewall,
            'admin.servers.firewall.ruleset' => P::ServersFirewall,
            'admin.servers.snapshots.store' => P::ServersSnapshotsCreate,
            'admin.servers.snapshots.destroy' => P::ServersSnapshotsDelete,
            'admin.servers.snapshots.rollback' => P::ServersSnapshotsRollback,
            'admin.servers.backups.store' => P::ServersBackupsCreate,
            'admin.servers.backups.destroy' => P::ServersBackupsDelete,
            'admin.servers.backups.restore' => P::ServersBackupsRestore,
            'admin.servers.backup-schedule' => P::ServersBackupsSchedule,
            'admin.servers.move' => P::ServersMove,
            'admin.servers.moves.finish' => P::ServersMove,
            'admin.servers.disk-move' => P::ServersDiskMove,
            'admin.servers.verify' => P::ServersVerify,
            'admin.servers.scripts.run' => P::ServersScriptsRun,
            'admin.guest-script-logs.show' => P::ServersScriptsRun,
            'admin.servers.test' => P::ServersTest,
            'admin.servers.trial-reset' => P::ServersTest,
            'admin.servers.apps' => P::ServersAppsManage,
            'admin.app-installations.action' => P::ServersAppsManage,
            'admin.app-installations.cancel' => P::ServersAppsManage,
            'admin.app-installations.retry' => P::ServersAppsManage,
            'admin.app-installations.uninstall' => P::ServersAppsManage,
            'admin.app-installations.upgrade' => P::ServersAppsManage,
            'admin.app-runs.cancel' => P::ServersAppsManage,
            'admin.app-logs.show' => P::ServersAppsManage,
            'admin.app-installations.outputs' => P::ServersAppsSecrets,
            'admin.servers.app-entitlements' => P::ServersAppsEntitlements,
            'admin.app-entitlements.destroy' => P::ServersAppsEntitlements,
            'admin.tasks.index' => P::ServersView,
            'admin.tasks.cancel' => P::TasksCancel,
            'admin.tasks.fail' => P::TasksFail,
            'admin.drifts.index' => P::DriftView,
            'admin.drifts.accept' => P::DriftManage,
            'admin.drifts.apply-power' => P::DriftManage,
            'admin.drifts.dismiss' => P::DriftManage,
            'admin.drifts.mark-error' => P::DriftManage,
            'admin.drifts.restore' => P::DriftManage,

            // Infrastructure
            'admin.locations.index' => P::LocationsView,
            'admin.locations.store' => P::LocationsManage,
            'admin.locations.update' => P::LocationsManage,
            'admin.locations.destroy' => P::LocationsManage,
            'admin.clusters.index' => P::ClustersView,
            'admin.clusters.show' => P::ClustersView,
            'admin.clusters.store' => P::ClustersManage,
            'admin.clusters.update' => P::ClustersManage,
            'admin.clusters.destroy' => P::ClustersManage,
            'admin.clusters.incoming' => P::ClustersManage,
            'admin.clusters.overcommit' => P::ClustersManage,
            'admin.clusters.sync' => P::ClustersSync,
            'admin.clusters.permissions' => P::ClustersSync,
            'admin.clusters.incoming.permissions' => P::ClustersSync,
            'admin.nodes.show' => P::NodesView,
            'admin.node-updates.index' => P::NodesView,
            'admin.node-updates.read' => P::ClustersSync,
            'admin.maintenance-windows.index' => P::NodesView,
            'admin.maintenance-windows.store' => P::NodesManage,
            'admin.maintenance-windows.finish' => P::NodesManage,
            'admin.maintenance-windows.destroy' => P::NodesManage,
            'admin.nodes.container-templates' => P::NodesView,
            'admin.nodes.update' => P::NodesManage,
            'admin.nodes.destroy' => P::NodesManage,
            'admin.node-disks.index' => P::NodesView,
            'admin.node-disks.destroy' => P::NodesManage,
            'admin.network-storages.index' => P::NodesView,
            'admin.network-storages.destroy' => P::NodesManage,
            'admin.ceph.index' => P::NodesView,
            'admin.backup-jobs.index' => P::NodesView,
            'admin.server-backups.index' => P::ServersView,
            'admin.storage-capabilities.index' => P::NodesView,
            'admin.storage.index' => P::NodesView,
            'admin.san.index' => P::NodesView,
            'admin.san.destroy' => P::NodesManage,
            'admin.node-pools.index' => P::NodesView,
            'admin.node-pools.destroy' => P::NodesManage,
            'admin.nodes.evacuate' => P::NodesEvacuate,
            'admin.backup-targets.index' => P::BackupTargetsView,
            'admin.backup-targets.store' => P::BackupTargetsManage,
            'admin.backup-targets.update' => P::BackupTargetsManage,
            'admin.storages.reader' => P::StoragesManage,
            'admin.storages.test-reader' => P::StoragesManage,
            'admin.servers.backups.export-copy' => P::ServersBackupsExport,
            'admin.servers.backups.download' => P::ServersBackupsDownload,
            'admin.storages.update' => P::StoragesManage,
            'admin.proxmox-templates.copies.store' => P::TemplatesCopy,
            'admin.template-copies.abandon' => P::TemplatesCopy,
            'admin.placement-groups.index' => P::PlacementGroupsView,
            'admin.placement-groups.store' => P::PlacementGroupsManage,
            'admin.placement-groups.update' => P::PlacementGroupsManage,
            'admin.placement-groups.destroy' => P::PlacementGroupsManage,

            // Networking
            'admin.ip-pools.index' => P::IpPoolsView,
            'admin.ip-pools.show' => P::IpPoolsView,
            'admin.ip-pools.rdns-export' => P::IpPoolsView,
            'admin.ip-pools.store' => P::IpPoolsManage,
            'admin.ip-pools.update' => P::IpPoolsManage,
            'admin.ip-pools.destroy' => P::IpPoolsManage,
            'admin.ip-pools.rdns-mark-applied' => P::IpPoolsManage,
            'admin.ip-addresses.store' => P::IpPoolsManage,
            'admin.ip-addresses.bulk' => P::IpPoolsManage,
            'admin.ip-addresses.keep-only' => P::IpPoolsManage,
            'admin.ip-addresses.update' => P::IpPoolsManage,
            'admin.ip-addresses.destroy' => P::IpPoolsManage,
            'admin.dns-providers.index' => P::DnsProvidersView,
            'admin.dns-providers.store' => P::DnsProvidersManage,
            'admin.dns-providers.update' => P::DnsProvidersManage,
            'admin.dns-providers.destroy' => P::DnsProvidersManage,
            'admin.dns-providers.test' => P::DnsProvidersManage,
            'admin.firewall-rulesets.index' => P::FirewallRulesetsView,
            'admin.firewall-rulesets.store' => P::FirewallRulesetsManage,
            'admin.firewall-rulesets.update' => P::FirewallRulesetsManage,
            'admin.firewall-rulesets.destroy' => P::FirewallRulesetsManage,

            // Catalogue
            'admin.packages.index' => P::PackagesView,
            'admin.packages.store' => P::PackagesManage,
            'admin.packages.update' => P::PackagesManage,
            'admin.packages.destroy' => P::PackagesManage,
            'admin.os-templates.index' => P::OsTemplatesView,
            'admin.os-templates.os-release' => P::OsTemplatesView,
            'admin.os-templates.scripts' => P::OsTemplatesView,
            'admin.os-templates.store' => P::OsTemplatesManage,
            'admin.os-templates.update' => P::OsTemplatesManage,
            'admin.os-templates.destroy' => P::OsTemplatesManage,
            'admin.os-templates.scripts.update' => P::OsTemplatesManage,
            'admin.os-templates.scripts.destroy' => P::OsTemplatesManage,
            'admin.os-templates.scripts.discard' => P::OsTemplatesManage,
            'admin.os-templates.scripts.publish' => P::OsTemplatesManage,
            'admin.os-templates.scripts.run' => ['all' => [P::OsTemplatesManage, P::ServersScriptsRun]],
            'admin.os-templates.custom-scripts.store' => P::OsTemplatesManage,
            'admin.os-templates.custom-scripts.update' => P::OsTemplatesManage,
            'admin.os-templates.custom-scripts.destroy' => P::OsTemplatesManage,
            'admin.os-templates.custom-scripts.draft' => P::OsTemplatesManage,
            'admin.os-templates.custom-scripts.discard' => P::OsTemplatesManage,
            'admin.os-templates.custom-scripts.move' => P::OsTemplatesManage,
            'admin.os-templates.custom-scripts.publish' => P::OsTemplatesManage,
            'admin.os-templates.custom-scripts.run' => ['all' => [P::OsTemplatesManage, P::ServersScriptsRun]],
            'admin.operating-systems.store' => P::OsTemplatesManage,
            'admin.operating-systems.update' => P::OsTemplatesManage,
            'admin.operating-systems.destroy' => P::OsTemplatesManage,
            'admin.operating-systems.versions.store' => P::OsTemplatesManage,
            'admin.operating-systems.versions.destroy' => P::OsTemplatesManage,
            'admin.container-templates.store' => P::OsTemplatesManage,
            'admin.container-templates.update' => P::OsTemplatesManage,
            'admin.container-templates.destroy' => P::OsTemplatesManage,
            'admin.apps.index' => P::AppsView,
            'admin.apps.edit' => P::AppsView,
            'admin.apps.diff' => P::AppsView,
            'admin.apps.export' => P::AppsView,
            'admin.apps.packages.show' => P::AppsView,
            'admin.apps.store' => P::AppsManage,
            'admin.apps.update' => P::AppsManage,
            'admin.apps.destroy' => P::AppsManage,
            'admin.apps.copy' => P::AppsManage,
            'admin.apps.import' => P::AppsManage,
            'admin.apps.publish' => P::AppsManage,
            'admin.apps.revert' => P::AppsManage,
            'admin.apps.systems' => P::AppsManage,
            'admin.apps.draft.save' => P::AppsManage,
            'admin.apps.draft.discard' => P::AppsManage,
            'admin.apps.draft.import' => P::AppsManage,
            'admin.apps.packages.store' => P::AppsManage,
            'admin.apps.packages.install' => P::AppsManage,
            'admin.apps.packages.remove' => P::AppsManage,
            'admin.apps.trial' => ['all' => [P::AppsManage, P::ServersTest]],

            // Billing systems
            'admin.billing-systems.index' => P::BillingView,
            'admin.webhooks.show' => P::BillingView,
            'admin.billing-systems.store' => P::BillingManage,
            'admin.billing-systems.update' => P::BillingManage,
            'admin.billing-systems.webhooks.store' => P::BillingManage,
            'admin.webhooks.update' => P::BillingManage,
            'admin.webhooks.destroy' => P::BillingManage,
            'admin.webhooks.ping' => P::BillingManage,
            'admin.webhooks.secret' => P::BillingManage,
            'admin.webhook-deliveries.redeliver' => P::BillingManage,
            'admin.billing-systems.tokens.store' => P::BillingTokensManage,
            'admin.api-tokens.destroy' => P::BillingTokensManage,

            // Panel
            'admin.reports.index' => P::ReportsView,
            'admin.reports.show' => P::ReportsView,
            'admin.reports.csv' => P::ReportsExport,
            // Each reads only those about records they may see.
            'admin.notices.index' => self::ANYONE,
            'admin.notices.acknowledge' => P::ErrorsResolve,
            'admin.activity.index' => P::AuditView,
            'admin.activity.export' => P::AuditExport,
            'admin.errors.index' => P::ErrorsView,
            'admin.errors.show' => P::ErrorsView,
            // Also needs the permission of what is checked: ErrorChecks::available().
            'admin.errors.check' => P::ErrorsView,
            'admin.errors.resolve' => P::ErrorsResolve,
            'admin.errors.reopen' => P::ErrorsResolve,
            'admin.errors.browser' => self::ANYONE,
            'admin.settings.index' => P::SettingsView,
            'admin.settings.edit' => P::SettingsView,
            'admin.settings.moved.network' => P::SettingsView,
            'admin.settings.moved.environment' => P::SettingsView,
            'admin.settings.moved.panel_backups' => P::SettingsView,
            'admin.maintenance.update' => P::MaintenanceManage,
            'admin.settings.update' => P::SettingsManage,
            'admin.settings.branding.store' => P::SettingsManage,
            'admin.settings.branding.destroy' => P::SettingsManage,
            // Owners only, checked by the controller (docs/adr/0081).
            'admin.settings.connections.edit' => P::SettingsManage,
            'admin.settings.connections.update' => P::SettingsManage,
            'admin.settings.connections.destroy' => P::SettingsManage,
            'admin.settings.connections.test' => P::SettingsManage,
            'admin.settings.google.start' => P::SettingsManage,
            'admin.settings.google.check' => P::SettingsManage,
            'admin.settings.test-email' => P::SettingsManage,
            'admin.themes.index' => P::ThemesManage,
            'admin.themes.store' => P::ThemesManage,
            'admin.energy.index' => P::EnergyView,
            'admin.energy.source' => P::EnergyManage,
            'admin.energy.store' => P::EnergyManage,
            'admin.energy.update' => P::EnergyManage,
            'admin.energy.destroy' => P::EnergyManage,
            'admin.modules.show' => P::ModulesUse,
            'admin.modules.frame' => P::ModulesUse,
            'admin.modules.call' => P::ModulesUse,
            'admin.devices.index' => P::ExtensionsView,
            'admin.extensions.index' => P::ExtensionsView,
            'admin.extensions.unlock' => P::ExtensionsManage,
            'admin.extensions.inspect' => P::ExtensionsManage,
            'admin.extensions.store' => P::ExtensionsManage,
            'admin.extensions.catalog' => P::ExtensionsManage,
            'admin.extensions.publisher' => P::ExtensionsManage,
            'admin.extensions.repair' => P::ExtensionsManage,
            'admin.extensions.rollback' => P::ExtensionsManage,
            'admin.extensions.destroy' => P::ExtensionsManage,
            'admin.extensions.scope' => P::ExtensionsManage,
            'admin.extensions.state' => P::ExtensionsManage,
            'admin.extensions.history.destroy' => P::ExtensionsManage,
            'admin.extensions.show' => P::ExtensionsView,
            'admin.extensions.certificate' => P::ExtensionsManage,
            'admin.extensions.devices.show' => P::ExtensionsView,
            'admin.extensions.devices.readings' => P::ExtensionsView,
            'admin.extensions.devices.store' => P::ExtensionsManage,
            'admin.extensions.devices.update' => P::ExtensionsManage,
            'admin.extensions.devices.limits' => P::ExtensionsManage,
            'admin.extensions.devices.storages' => ['all' => [P::ExtensionsManage, P::NodesView]],
            'admin.extensions.devices.read' => P::ExtensionsManage,
            'admin.extensions.devices.destroy' => P::ExtensionsManage,
            'admin.system-health' => P::SystemHealthView,
            'admin.system-health.failed-jobs.destroy' => P::ErrorsResolve,
            'admin.updates.index' => P::UpdatesManage,
            'admin.updates.check' => P::UpdatesManage,
            'admin.updates.install' => P::UpdatesManage,
            'admin.panel-backups.index' => P::PanelBackupsView,
            'admin.panel-backups.store' => P::PanelBackupsManage,
            'admin.panel-backups.verify' => P::PanelBackupsManage,
            'admin.panel-backups.email' => P::PanelBackupsManage,
            'admin.panel-backups.test' => P::PanelBackupsManage,
            'admin.panel-backups.download' => P::PanelBackupsManage,
            'admin.panel-backups.file' => P::PanelBackupsManage,
            'admin.panel-backups.destroy' => P::PanelBackupsManage,
            'admin.panel-backups.preview' => P::PanelBackupsRestore,
            'admin.panel-backups.restore' => P::PanelBackupsRestore,
            'admin.users.index' => P::UsersView,
            'admin.users.store' => P::UsersManage,
            'admin.users.update' => P::UsersManage,
            'admin.users.disable' => P::UsersManage,
            'admin.users.enable' => P::UsersManage,
            'admin.users.two-factor.reset' => P::UsersManage,
            'admin.users.sessions.destroy' => P::UsersManage,
            'admin.roles.store' => P::RolesManage,
            'admin.roles.update' => P::RolesManage,
            'admin.roles.destroy' => P::RolesManage,
        ];
    }

    /**
     * Whether the request's route may be used by the user's permissions.
     *
     * @param  callable(P): bool  $has
     */
    public static function allows(Request $request, callable $has): bool
    {
        $name = $request->route()?->getName();
        if (in_array($name, ['admin.reports.show', 'admin.reports.csv'], true) && $request->route('report') === 'energy' && ! $has(P::EnergyView)) {
            return false;
        }

        $rule = is_string($name) ? (self::map()[$name] ?? null) : null;

        return match (true) {
            $rule === null => false,
            $rule === self::ANYONE => true,
            $rule instanceof P => $has($rule),
            $rule instanceof \Closure => ($permission = $rule($request)) !== null && $has($permission),
            isset($rule['any']) => array_filter($rule['any'], $has) !== [],
            default => count(array_filter($rule['all'], $has)) === count($rule['all']),
        };
    }

    /**
     * Whether a route without parameters that decide its permission is open
     * to someone holding $has (for links and landing pages, not a check of
     * a request).
     *
     * @param  callable(P): bool  $has
     */
    public static function allowsName(string $name, callable $has): bool
    {
        $rule = self::map()[$name] ?? null;

        return match (true) {
            $rule === null, $rule instanceof \Closure => false,
            $rule === self::ANYONE => true,
            $rule instanceof P => $has($rule),
            isset($rule['any']) => array_filter($rule['any'], $has) !== [],
            default => count(array_filter($rule['all'], $has)) === count($rule['all']),
        };
    }

    private static function power(Request $request): ?P
    {
        $action = $request->route('action');

        return is_string($action) ? P::tryFrom('servers.power.'.$action) : null;
    }
}

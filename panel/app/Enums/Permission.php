<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * One operation an administrator may be allowed to perform (docs/adr/0067 §1).
 * Roles hold lists of these values; users may have extra allows and denies.
 *
 * A global permission changes something every location shares, so it only
 * counts for users whose resource scope is unrestricted.
 */
enum Permission: string
{
    case DashboardView = 'dashboard.view';

    case ServersView = 'servers.view';
    case ServersCreate = 'servers.create';
    case ServersAdopt = 'servers.adopt';
    case ServersTerminate = 'servers.terminate';
    case ServersPowerStart = 'servers.power.start';
    case ServersPowerShutdown = 'servers.power.shutdown';
    case ServersPowerStop = 'servers.power.stop';
    case ServersPowerReboot = 'servers.power.reboot';
    case ServersSuspend = 'servers.suspend';
    case ServersReinstall = 'servers.reinstall';
    case ServersRebuild = 'servers.rebuild';
    case ServersRetry = 'servers.retry';
    case ServersConsole = 'servers.console';
    case ServersPasswordReveal = 'servers.password.reveal';
    case ServersPasswordReset = 'servers.password.reset';
    case ServersSshKeys = 'servers.ssh_keys';
    case ServersHostname = 'servers.hostname';
    case ServersResourcesCpu = 'servers.resources.cpu';
    case ServersResourcesMemory = 'servers.resources.memory';
    case ServersResourcesDisk = 'servers.resources.disk';
    case ServersResourcesTraffic = 'servers.resources.traffic';
    case ServersResourcesPackage = 'servers.resources.package';
    case ServersLimits = 'servers.limits';
    case ServersAddresses = 'servers.addresses';
    case ServersRdns = 'servers.rdns';
    case ServersFirewall = 'servers.firewall';
    case ServersSnapshotsCreate = 'servers.snapshots.create';
    case ServersSnapshotsDelete = 'servers.snapshots.delete';
    case ServersSnapshotsRollback = 'servers.snapshots.rollback';
    case ServersBackupsDownload = 'servers.backups.download';
    case ServersBackupsExport = 'servers.backups.export';
    case BackupTargetsView = 'backup_targets.view';
    case BackupTargetsManage = 'backup_targets.manage';
    case ServersBackupsCreate = 'servers.backups.create';
    case ServersBackupsDelete = 'servers.backups.delete';
    case ServersBackupsRestore = 'servers.backups.restore';
    case ServersBackupsSchedule = 'servers.backups.schedule';
    case ServersMove = 'servers.move';
    case ServersDiskMove = 'servers.disk_move';
    case ServersVerify = 'servers.verify';
    case ServersScriptsRun = 'servers.scripts.run';
    case ServersTest = 'servers.test';
    case ServersAppsManage = 'servers.apps.manage';
    case ServersAppsSecrets = 'servers.apps.secrets';
    case ServersAppsEntitlements = 'servers.apps.entitlements';
    case TasksCancel = 'tasks.cancel';
    case TasksFail = 'tasks.fail';
    case NotesManage = 'notes.manage';
    case NotesDelete = 'notes.delete';
    case DriftView = 'drift.view';
    case DriftManage = 'drift.manage';

    case LocationsView = 'locations.view';
    case LocationsManage = 'locations.manage';
    case ClustersView = 'clusters.view';
    case ClustersManage = 'clusters.manage';
    case ClustersSync = 'clusters.sync';
    case NodesView = 'nodes.view';
    case NodesManage = 'nodes.manage';
    case NodesEvacuate = 'nodes.evacuate';
    case StoragesManage = 'storages.manage';
    case TemplatesCopy = 'templates.copy';
    case PlacementGroupsView = 'placement_groups.view';
    case PlacementGroupsManage = 'placement_groups.manage';
    case IpPoolsView = 'ip_pools.view';
    case IpPoolsManage = 'ip_pools.manage';

    case DnsProvidersView = 'dns_providers.view';
    case DnsProvidersManage = 'dns_providers.manage';
    case FirewallRulesetsView = 'firewall_rulesets.view';
    case FirewallRulesetsManage = 'firewall_rulesets.manage';
    case PackagesView = 'packages.view';
    case PackagesManage = 'packages.manage';
    case OsTemplatesView = 'os_templates.view';
    case OsTemplatesManage = 'os_templates.manage';
    case AppsView = 'apps.view';
    case AppsManage = 'apps.manage';

    case BillingView = 'billing.view';
    case BillingManage = 'billing.manage';
    case BillingTokensManage = 'billing.tokens.manage';

    case EnergyView = 'energy.view';
    case EnergyManage = 'energy.manage';
    case ReportsView = 'reports.view';
    case ReportsExport = 'reports.export';
    case SettingsView = 'settings.view';
    case MaintenanceManage = 'maintenance.manage';
    case SettingsManage = 'settings.manage';
    case ThemesManage = 'themes.manage';
    case ModulesUse = 'modules.use';
    case ModulesAct = 'modules.act';
    case ExtensionsView = 'extensions.view';
    case ExtensionsManage = 'extensions.manage';
    case SystemHealthView = 'system_health.view';
    case ErrorsView = 'errors.view';
    case ErrorsResolve = 'errors.resolve';
    case UpdatesManage = 'updates.manage';
    case PanelBackupsView = 'panel_backups.view';
    case PanelBackupsManage = 'panel_backups.manage';
    case PanelBackupsRestore = 'panel_backups.restore';
    case UsersView = 'users.view';
    case UsersManage = 'users.manage';
    case RolesManage = 'roles.manage';
    case AuditView = 'audit.view';
    case AuditExport = 'audit.export';

    /**
     * The group the permission is listed under on the role form (an English key).
     */
    public function group(): string
    {
        return match (true) {
            $this === self::DashboardView => 'Dashboard',
            str_starts_with($this->value, 'servers.apps.') => 'Server apps',
            str_starts_with($this->value, 'servers.snapshots.'),
            str_starts_with($this->value, 'servers.backups.') => 'Snapshots and backups',
            str_starts_with($this->value, 'servers.power.'), $this === self::ServersSuspend => 'Power',
            str_starts_with($this->value, 'servers.resources.'), $this === self::ServersLimits => 'Resources and limits',
            in_array($this, [self::ServersAddresses, self::ServersRdns, self::ServersFirewall], true) => 'Server network',
            str_starts_with($this->value, 'servers.'), str_starts_with($this->value, 'tasks.'),
            str_starts_with($this->value, 'notes.'), str_starts_with($this->value, 'drift.') => 'Servers',
            in_array($this, [self::IpPoolsView, self::IpPoolsManage, self::DnsProvidersView, self::DnsProvidersManage, self::FirewallRulesetsView, self::FirewallRulesetsManage], true) => 'Networking',
            str_starts_with($this->value, 'locations.'), str_starts_with($this->value, 'clusters.'),
            str_starts_with($this->value, 'nodes.'), str_starts_with($this->value, 'storages.'),
            str_starts_with($this->value, 'templates.'), str_starts_with($this->value, 'placement_groups.') => 'Infrastructure',
            str_starts_with($this->value, 'packages.'), str_starts_with($this->value, 'os_templates.'),
            str_starts_with($this->value, 'apps.') => 'Catalogue',
            str_starts_with($this->value, 'energy.') => 'Energy',
            str_starts_with($this->value, 'billing.') => 'Billing systems',
            str_starts_with($this->value, 'users.'), str_starts_with($this->value, 'roles.'),
            str_starts_with($this->value, 'audit.') => 'Administrators and audit',
            $this === self::ModulesUse, $this === self::ModulesAct => 'Panel modules',
            default => 'Panel',
        };
    }

    /**
     * What the permission allows, shown on the role form (an English key).
     */
    public function label(): string
    {
        return match ($this) {
            self::DashboardView => 'View the dashboard',
            self::ServersView => 'View servers, their tasks and statistics',
            self::ServersCreate => 'Create servers, also in bulk',
            self::ServersAdopt => 'Adopt existing VMs',
            self::ServersTerminate => 'Terminate servers, also in bulk',
            self::ServersPowerStart => 'Start servers',
            self::ServersPowerShutdown => 'Shut servers down',
            self::ServersPowerStop => 'Stop servers',
            self::ServersPowerReboot => 'Restart servers',
            self::ServersSuspend => 'Suspend and unsuspend servers',
            self::ServersReinstall => 'Reinstall servers',
            self::ServersRebuild => 'Rebuild failed servers from scratch',
            self::ServersRetry => 'Retry failed server tasks',
            self::ServersConsole => 'Open the console',
            self::ServersPasswordReveal => 'Show root passwords',
            self::ServersPasswordReset => 'Reset root passwords',
            self::ServersSshKeys => 'Change SSH keys',
            self::ServersHostname => 'Change hostnames',
            self::ServersResourcesCpu => 'Change CPU',
            self::ServersResourcesMemory => 'Change memory',
            self::ServersResourcesDisk => 'Change disk size and limits',
            self::ServersResourcesTraffic => 'Change traffic quota and port speed',
            self::ServersResourcesPackage => 'Change package and other resources',
            self::ServersLimits => 'Change usage exemptions and reinstall limits',
            self::ServersAddresses => 'Change IP addresses',
            self::ServersRdns => 'Change reverse DNS',
            self::ServersFirewall => 'Change server firewalls',
            self::ServersSnapshotsCreate => 'Take snapshots',
            self::ServersSnapshotsDelete => 'Delete snapshots',
            self::ServersSnapshotsRollback => 'Roll back to snapshots',
            self::ServersBackupsDownload => 'Download server backups',
            self::ServersBackupsExport => 'Export server backups',
            self::BackupTargetsView => 'View backup targets',
            self::BackupTargetsManage => 'Manage backup targets',
            self::ServersBackupsCreate => 'Take backups',
            self::ServersBackupsDelete => 'Delete backups',
            self::ServersBackupsRestore => 'Restore backups',
            self::ServersBackupsSchedule => 'Change backup schedules',
            self::ServersMove => 'Move servers to other nodes',
            self::ServersDiskMove => 'Move server disks to other storages',
            self::ServersVerify => 'Run checks from inside servers',
            self::ServersScriptsRun => 'Run custom scripts and read their logs',
            self::ServersTest => 'Mark test servers and reset them after trials',
            self::ServersAppsManage => 'Install, upgrade, remove and run apps',
            self::ServersAppsSecrets => 'Show app outputs and secrets',
            self::ServersAppsEntitlements => 'Grant and revoke paid apps',
            self::TasksCancel => 'Cancel tasks',
            self::TasksFail => 'Mark stuck tasks as failed',
            self::NotesManage => 'Write and edit internal notes',
            self::NotesDelete => 'Delete internal notes',
            self::DriftView => 'View the drift report',
            self::DriftManage => 'Act on drift',
            self::LocationsView => 'View locations',
            self::LocationsManage => 'Manage locations',
            self::ClustersView => 'View clusters',
            self::ClustersManage => 'Manage clusters and their tokens',
            self::ClustersSync => 'Sync clusters and check permissions',
            self::NodesView => 'View nodes',
            self::NodesManage => 'Manage nodes, maintenance and disks',
            self::NodesEvacuate => 'Evacuate nodes',
            self::StoragesManage => 'Manage storages',
            self::TemplatesCopy => 'Copy VM templates between nodes',
            self::PlacementGroupsView => 'View placement groups',
            self::PlacementGroupsManage => 'Manage placement groups',
            self::IpPoolsView => 'View IP pools and export rDNS',
            self::IpPoolsManage => 'Manage IP pools and addresses',
            self::DnsProvidersView => 'View DNS providers',
            self::DnsProvidersManage => 'Manage DNS providers',
            self::FirewallRulesetsView => 'View firewall rule sets',
            self::FirewallRulesetsManage => 'Manage firewall rule sets',
            self::PackagesView => 'View packages',
            self::PackagesManage => 'Manage packages',
            self::OsTemplatesView => 'View OS templates',
            self::OsTemplatesManage => 'Manage OS templates, operating systems and their scripts',
            self::AppsView => 'View apps',
            self::AppsManage => 'Manage, edit and install apps',
            self::BillingView => 'View billing systems and webhooks',
            self::BillingManage => 'Manage billing systems and webhooks',
            self::BillingTokensManage => 'Create and revoke API tokens',
            self::EnergyView => 'View energy and cost',
            self::EnergyManage => 'Manage energy sources and tariffs',
            self::ReportsView => 'View reports',
            self::ReportsExport => 'Export reports as CSV',
            self::SettingsView => 'View panel settings',
            self::MaintenanceManage => 'Start and end customer maintenance',
            self::SettingsManage => 'Change panel settings and branding',
            self::ThemesManage => 'Manage themes',
            self::ModulesUse => 'Open panel modules',
            self::ModulesAct => 'Run management actions in panel modules',
            self::ExtensionsView => 'View extensions',
            self::ExtensionsManage => 'Install and manage extensions',
            self::SystemHealthView => 'View system health',
            self::ErrorsView => 'View the error center',
            self::ErrorsResolve => 'Mark errors as resolved',
            self::UpdatesManage => 'Check for and view updates',
            self::PanelBackupsView => 'View panel backups',
            self::PanelBackupsManage => 'Take, check, download and delete panel backups',
            self::PanelBackupsRestore => 'Restore the panel from a backup',
            self::UsersView => 'View administrators',
            self::UsersManage => 'Create, change and disable administrators',
            self::RolesManage => 'Manage roles',
            self::AuditView => 'View the activity log',
            self::AuditExport => 'Export the activity log',
        };
    }

    /**
     * Whether it changes something every location shares (docs/adr/0067 §1.1).
     */
    public function isGlobal(): bool
    {
        return in_array($this, [
            self::BackupTargetsManage,
            self::DnsProvidersManage,
            self::FirewallRulesetsManage,
            self::PackagesManage,
            self::OsTemplatesManage,
            self::AppsManage,
            self::BillingView, self::BillingManage, self::BillingTokensManage,
            self::SettingsView, self::SettingsManage, self::MaintenanceManage, self::ThemesManage, self::ExtensionsView, self::ExtensionsManage, self::UpdatesManage, self::SystemHealthView,
            self::PanelBackupsView, self::PanelBackupsManage, self::PanelBackupsRestore,
            self::UsersView, self::UsersManage, self::RolesManage,
        ], true);
    }

    /**
     * @return list<self>
     */
    public static function viewing(): array
    {
        return array_values(array_filter(self::cases(), fn (self $p): bool => str_ends_with($p->value, '.view')));
    }

    /**
     * @param  iterable<mixed>  $values
     * @return list<self>
     */
    public static function fromValues(iterable $values): array
    {
        $found = [];
        foreach ($values as $value) {
            $permission = is_string($value) ? self::tryFrom($value) : null;
            if ($permission !== null && ! in_array($permission, $found, true)) {
                $found[] = $permission;
            }
        }

        return $found;
    }
}

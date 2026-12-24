<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Enums\Permission;

/**
 * The roles every installation starts with (docs/adr/0067 §1.3). All but
 * Owner may be edited afterwards; Owner always holds every permission.
 */
final class BuiltInRoles
{
    public const OWNER = 'Owner';

    /**
     * @return array<string, array{description: string, owner: bool, permissions: list<Permission>}>
     */
    public static function all(): array
    {
        $views = Permission::viewing();

        return [
            self::OWNER => [
                'description' => 'Every permission and every resource. Cannot be changed or deleted.',
                'owner' => true,
                'permissions' => [],
            ],
            'System administrator' => [
                'description' => 'Everything except administrators, roles, the activity log, updates and panel backups.',
                'owner' => false,
                'permissions' => self::allExcept([
                    Permission::UsersView, Permission::UsersManage, Permission::RolesManage,
                    Permission::AuditView, Permission::AuditExport, Permission::UpdatesManage,
                    Permission::PanelBackupsManage, Permission::PanelBackupsRestore,
                ]),
            ],
            'Technical support' => [
                'description' => 'Views servers and their statistics, starts and restarts them and follows tasks.',
                'owner' => false,
                'permissions' => [
                    Permission::DashboardView, Permission::ServersView,
                    Permission::ServersPowerStart, Permission::ServersPowerReboot,
                    Permission::TasksCancel, Permission::NotesManage,
                    Permission::ErrorsView, Permission::ErrorsResolve,
                ],
            ],
            'Network administrator' => [
                'description' => 'Views servers and manages their addresses, reverse DNS and firewalls, IP pools and DNS providers.',
                'owner' => false,
                'permissions' => [
                    Permission::DashboardView, Permission::ServersView,
                    Permission::ServersAddresses, Permission::ServersRdns, Permission::ServersFirewall,
                    Permission::NotesManage,
                    Permission::IpPoolsView, Permission::IpPoolsManage,
                    Permission::DnsProvidersView, Permission::DnsProvidersManage,
                    Permission::FirewallRulesetsView,
                    Permission::ErrorsView, Permission::ErrorsResolve,
                ],
            ],
            'Read only' => [
                'description' => 'Sees everything in its scope and changes nothing.',
                'owner' => false,
                'permissions' => $views,
            ],
            'Auditor' => [
                'description' => 'Sees everything in its scope and the activity log, and exports the log.',
                'owner' => false,
                'permissions' => [...$views, Permission::AuditView, Permission::AuditExport],
            ],
        ];
    }

    /**
     * @param  list<Permission>  $excluded
     * @return list<Permission>
     */
    private static function allExcept(array $excluded): array
    {
        $permissions = [];
        foreach (Permission::cases() as $permission) {
            if (! in_array($permission, $excluded, true)) {
                $permissions[] = $permission;
            }
        }

        return $permissions;
    }
}

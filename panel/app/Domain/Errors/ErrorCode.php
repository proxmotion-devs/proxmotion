<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use App\Enums\Permission;

/**
 * The stable, untranslated code of every error the panel explains
 * (docs/adr/0073 §3). What each one means and how to fix it is in ErrorCatalog.
 */
enum ErrorCode: string
{
    // Proxmox
    case ProxmoxUnreachable = 'proxmox_unreachable';
    case ProxmoxAccessDenied = 'proxmox_access_denied';
    case ProxmoxTlsFailed = 'proxmox_tls_failed';
    case ProxmoxTaskFailed = 'proxmox_task_failed';
    case ProxmoxRequestFailed = 'proxmox_request_failed';
    case StorageFull = 'storage_full';
    case NetworkBridgeMissing = 'network_bridge_missing';
    case VmLocked = 'vm_locked';
    case ForeignVm = 'foreign_vm';

    // Server operations
    case PipelineStageFailed = 'pipeline_stage_failed';
    case TaskDeadlineExceeded = 'task_deadline_exceeded';
    case ServerOrderFailed = 'server_order_failed';
    case TemplateCopyFailed = 'template_copy_failed';

    // Inside servers
    case GuestAgentUnavailable = 'guest_agent_unavailable';
    case GuestCommandDisabled = 'guest_command_disabled';
    case GuestCommandFailed = 'guest_command_failed';
    case GuestScriptFailed = 'guest_script_failed';
    case GuestGatewayUnreachable = 'guest_gateway_unreachable';
    case GuestAddressMissing = 'guest_address_missing';
    case GuestDnsFailed = 'guest_dns_failed';
    case GuestCheckFailed = 'guest_check_failed';
    case AppInstallFailed = 'app_install_failed';
    case AppRunFailed = 'app_run_failed';

    // Deliveries
    case WebhookDeliveryFailed = 'webhook_delivery_failed';
    case MailDeliveryFailed = 'mail_delivery_failed';
    case ChatDeliveryFailed = 'chat_delivery_failed';
    case DnsPublishFailed = 'dns_publish_failed';

    // The panel itself
    case QueueJobFailed = 'queue_job_failed';
    case ScheduledCommandFailed = 'scheduled_command_failed';
    case HeartbeatMissed = 'heartbeat_missed';
    case DatabaseFailed = 'database_failed';
    case RedisUnavailable = 'redis_unavailable';
    case WebRequestFailed = 'web_request_failed';
    case BrowserRuntimeFailed = 'browser_runtime_failed';
    case PanelHealthFailed = 'panel_health_failed';
    case ConsoleOriginsMissing = 'console_origins_missing';
    case HostServiceFailed = 'host_service_failed';
    case PanelInstallFailed = 'panel_install_failed';
    case ComponentCheckFailed = 'component_check_failed';
    case PanelUpgradeFailed = 'panel_upgrade_failed';
    case PanelBackupFailed = 'panel_backup_failed';
    case BackupExportFailed = 'backup_export_failed';
    case PanelBackupEmailFailed = 'panel_backup_email_failed';
    case PanelBackupTargetFailed = 'panel_backup_target_failed';
    case ErrorsDropped = 'errors_dropped';
    case Unknown = 'unknown_error';

    /**
     * @return 'critical'|'error'|'warning'
     */
    public function severity(): string
    {
        return match ($this) {
            self::ProxmoxUnreachable, self::ProxmoxAccessDenied, self::ProxmoxTlsFailed, self::StorageFull,
            self::HeartbeatMissed, self::DatabaseFailed, self::RedisUnavailable, self::ConsoleOriginsMissing,
            self::HostServiceFailed, self::PanelUpgradeFailed => 'critical',
            self::GuestDnsFailed, self::GuestCheckFailed, self::GuestScriptFailed, self::BrowserRuntimeFailed,
            self::ComponentCheckFailed, self::PanelHealthFailed, self::ErrorsDropped => 'warning',
            default => 'error',
        };
    }

    /**
     * What an administrator must hold when the error is about no record of its own.
     */
    public function permission(): Permission
    {
        return match ($this) {
            self::ProxmoxUnreachable, self::ProxmoxAccessDenied, self::ProxmoxTlsFailed, self::ProxmoxTaskFailed,
            self::ProxmoxRequestFailed, self::StorageFull, self::NetworkBridgeMissing, self::TemplateCopyFailed => Permission::ClustersView,
            self::VmLocked, self::ForeignVm, self::PipelineStageFailed, self::TaskDeadlineExceeded, self::ServerOrderFailed,
            self::GuestAgentUnavailable, self::GuestCommandDisabled, self::GuestCommandFailed, self::GuestScriptFailed,
            self::GuestGatewayUnreachable, self::GuestAddressMissing, self::GuestDnsFailed, self::GuestCheckFailed,
            self::AppInstallFailed, self::AppRunFailed => Permission::ServersView,
            self::WebhookDeliveryFailed => Permission::BillingView,
            self::DnsPublishFailed => Permission::IpPoolsView,
            self::BackupExportFailed => Permission::ServersView,
            self::PanelBackupFailed, self::PanelBackupEmailFailed, self::PanelBackupTargetFailed => Permission::PanelBackupsView,
            self::ComponentCheckFailed, self::PanelInstallFailed, self::PanelUpgradeFailed => Permission::UpdatesManage,
            default => Permission::SystemHealthView,
        };
    }

    /**
     * The safe parameters an occurrence may carry, also the placeholders of its texts.
     *
     * @return list<string>
     */
    public function parameters(): array
    {
        return match ($this) {
            self::PipelineStageFailed, self::TaskDeadlineExceeded => ['operation', 'step'],
            self::GuestGatewayUnreachable => ['gateway', 'bridge', 'vlan', 'vlan_aware'],
            self::GuestScriptFailed => ['script'],
            self::GuestCheckFailed => ['check'],
            self::AppInstallFailed, self::AppRunFailed => ['app', 'step'],
            self::WebhookDeliveryFailed => ['event', 'attempt', 'status'],
            self::DnsPublishFailed => ['pool', 'address'],
            self::QueueJobFailed => ['job', 'exception'],
            self::ScheduledCommandFailed => ['command', 'exception'],
            self::HeartbeatMissed => ['component'],
            self::WebRequestFailed => ['route', 'exception'],
            self::BrowserRuntimeFailed => ['asset', 'line'],
            self::PanelHealthFailed => ['check'],
            self::HostServiceFailed => ['unit', 'state'],
            self::PanelBackupTargetFailed => ['target'],
            self::ChatDeliveryFailed => ['chat'],
            self::PanelUpgradeFailed => ['version'],
            self::ErrorsDropped => ['count'],
            self::Unknown => ['exception'],
            default => [],
        };
    }

    /**
     * Whether what it says tells two of its errors apart.
     */
    public function groupsByMessage(): bool
    {
        return in_array($this, [
            self::Unknown, self::WebRequestFailed, self::BrowserRuntimeFailed, self::QueueJobFailed,
            self::ScheduledCommandFailed, self::ProxmoxRequestFailed, self::ProxmoxTaskFailed,
        ], true);
    }

    /**
     * Whether it is mailed as "an error was recorded": serious ones that no
     * other notification reports. Failed tasks, app scripts, cluster syncs,
     * webhooks and panel backups have their own (docs/adr/0044). A mail that
     * cannot be delivered never sends another one.
     */
    public function notifies(string $source): bool
    {
        return $this->severity() !== 'warning'
            && ! in_array($this, [self::MailDeliveryFailed, self::ChatDeliveryFailed], true)
            && ! in_array($source, ['task', 'app', 'app_run', 'sync', 'webhook', 'panel_backup'], true);
    }
}

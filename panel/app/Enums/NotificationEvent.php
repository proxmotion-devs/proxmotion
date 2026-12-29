<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Events administrators can get email about (docs/adr/0044).
 */
enum NotificationEvent: string
{
    case TaskFailed = 'task_failed';
    case BackupFailed = 'backup_failed';
    case PanelBackupFailed = 'panel_backup_failed';
    case AppFailed = 'app_failed';
    case UsageExceeded = 'usage_exceeded';
    case DriftDetected = 'drift_detected';
    case ClusterUnreachable = 'cluster_unreachable';
    case DeviceUnhealthy = 'device_unhealthy';
    case StorageUnhealthy = 'storage_unhealthy';
    case BackupJobUnhealthy = 'backup_job_unhealthy';
    case NodeMaintenance = 'node_maintenance';
    case WebhookFailed = 'webhook_failed';
    case ComponentVulnerability = 'component_vulnerability';
    case PanelUpdate = 'panel_update';
    case AdminCreated = 'admin_created';
    case ErrorRecorded = 'error_recorded';

    /**
     * What an administrator gets before choosing events of their own.
     *
     * @return list<self>
     */
    public static function defaults(): array
    {
        return [self::TaskFailed, self::BackupFailed, self::PanelBackupFailed, self::ClusterUnreachable, self::StorageUnhealthy, self::DeviceUnhealthy, self::BackupJobUnhealthy, self::NodeMaintenance, self::WebhookFailed, self::AdminCreated, self::ErrorRecorded];
    }

    /** Most urgent first. */
    public const array SEVERITIES = ['critical', 'warning', 'info'];

    public const array CATEGORIES = ['infrastructure', 'servers', 'billing', 'security', 'panel'];

    public function severity(): string
    {
        return match ($this) {
            self::ClusterUnreachable, self::StorageUnhealthy, self::PanelBackupFailed, self::ComponentVulnerability => 'critical',
            self::PanelUpdate, self::AdminCreated, self::NodeMaintenance => 'info',
            default => 'warning',
        };
    }

    public function category(): string
    {
        return match ($this) {
            self::ClusterUnreachable, self::StorageUnhealthy, self::DeviceUnhealthy, self::BackupJobUnhealthy, self::DriftDetected, self::NodeMaintenance => 'infrastructure',
            self::TaskFailed, self::BackupFailed, self::AppFailed, self::UsageExceeded => 'servers',
            self::WebhookFailed => 'billing',
            self::ComponentVulnerability, self::AdminCreated => 'security',
            self::PanelBackupFailed, self::PanelUpdate, self::ErrorRecorded => 'panel',
        };
    }

    /** Whether it is a state the panel notices the end of (docs/adr/0096 §3). */
    public function lasts(): bool
    {
        return in_array($this, [self::ClusterUnreachable, self::StorageUnhealthy, self::DeviceUnhealthy, self::BackupJobUnhealthy, self::WebhookFailed, self::PanelBackupFailed, self::ComponentVulnerability, self::PanelUpdate], true);
    }

    /** Whether its end is news, and worth reminders until then. */
    public function tellsRecovery(): bool
    {
        return $this->lasts() && ! in_array($this, [self::ComponentVulnerability, self::PanelUpdate], true);
    }

    /**
     * Admin label (English key).
     */
    public function label(): string
    {
        return match ($this) {
            self::TaskFailed => 'A server task failed',
            self::BackupFailed => 'A scheduled backup failed',
            self::PanelBackupFailed => 'A scheduled or pre-update panel backup failed',
            self::AppFailed => 'An app script failed',
            self::UsageExceeded => 'A server went over a quota or usage limit',
            self::DriftDetected => 'Drift was found between the panel and Proxmox',
            self::ClusterUnreachable => 'A cluster cannot be reached',
            self::DeviceUnhealthy => 'A device reported a problem',
            self::StorageUnhealthy => 'A storage or disk is in worse health',
            self::BackupJobUnhealthy => 'A backup or replication job of Proxmox failed or did not run',
            self::NodeMaintenance => 'The planned maintenance of a node began, ended or did not end in time',
            self::WebhookFailed => 'A billing system did not receive a webhook',
            self::ComponentVulnerability => 'A panel component has a known vulnerability',
            self::PanelUpdate => 'A panel update is available',
            self::AdminCreated => 'An administrator account was created',
            self::ErrorRecorded => 'A serious error was recorded in the error center',
        };
    }
}

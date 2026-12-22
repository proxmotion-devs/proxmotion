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
    case StorageUnhealthy = 'storage_unhealthy';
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
        return [self::TaskFailed, self::BackupFailed, self::PanelBackupFailed, self::ClusterUnreachable, self::StorageUnhealthy, self::WebhookFailed, self::AdminCreated, self::ErrorRecorded];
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
            self::StorageUnhealthy => 'A storage or disk is in worse health',
            self::WebhookFailed => 'A billing system did not receive a webhook',
            self::ComponentVulnerability => 'A panel component has a known vulnerability',
            self::PanelUpdate => 'A panel update is available',
            self::AdminCreated => 'An administrator account was created',
            self::ErrorRecorded => 'A serious error was recorded in the error center',
        };
    }
}

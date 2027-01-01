import type { AppInstallationStatus, StatusTone } from '@/types/admin';

export const installationStatusLabels: Record<AppInstallationStatus, string> = {
    queued: 'Queued',
    installing: 'Installing',
    installed: 'Installed',
    failed: 'Failed',
    uninstalling: 'Uninstalling',
    uninstall_failed: 'Uninstall failed',
    upgrading: 'Upgrading',
    upgrade_failed: 'Upgrade failed',
    removed: 'Removed',
};
export const installationStatusTone: Record<AppInstallationStatus, StatusTone> =
    {
        queued: 'neutral',
        installing: 'progress',
        installed: 'success',
        failed: 'danger',
        uninstalling: 'progress',
        uninstall_failed: 'danger',
        upgrading: 'progress',
        upgrade_failed: 'danger',
        removed: 'neutral',
    };

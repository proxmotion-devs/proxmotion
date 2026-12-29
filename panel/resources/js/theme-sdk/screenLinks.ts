import {
    index as extensions,
    show as extension,
} from '@/routes/admin/extensions';
import { index as devices } from '@/routes/admin/devices';
import { index as energy } from '@/routes/admin/energy';
import { show as extensionDevice } from '@/routes/admin/extensions/devices';
import { index as backupTargets } from '@/routes/admin/backup-targets';
import { index as updates } from '@/routes/admin/updates';
import {
    index as panelBackups,
    download as panelBackupDownload,
    preview as panelBackupPreview,
} from '@/routes/admin/panel-backups';
import { edit as panelSettingsPage } from '@/routes/admin/settings';
import { edit as connection } from '@/routes/admin/settings/connections';
import { index as administrators } from '@/routes/admin/users';
import {
    create as createBatch,
    show as showBatch,
} from '@/routes/admin/server-batches';
import { index as packages } from '@/routes/admin/packages';
import { index as placementGroups } from '@/routes/admin/placement-groups';
import { show as showCluster } from '@/routes/admin/clusters';
import { show as showNode } from '@/routes/admin/nodes';
import { show as showServer } from '@/routes/admin/servers';
import { index as themes } from '@/routes/admin/themes';
import { edit as appearanceSettings } from '@/routes/appearance';
import { help } from '@/routes/admin';
import { index as apps } from '@/routes/admin/apps';
import { index as billingSystems } from '@/routes/admin/billing-systems';
import { index as locations } from '@/routes/admin/locations';
import { create as createServer } from '@/routes/admin/servers';
import { edit as notificationsSettings } from '@/routes/notifications';
import { edit as profileSettings } from '@/routes/profile';
import { systemHealth } from '@/routes/admin';
import { dashboard } from '@/routes/admin';
import { index as clusters } from '@/routes/admin/clusters';
import { index as ipPools } from '@/routes/admin/ip-pools';
import { index as drifts } from '@/routes/admin/drifts';
import { index as disks } from '@/routes/admin/node-disks';
import { index as backupJobs } from '@/routes/admin/backup-jobs';
import { index as allServerBackups } from '@/routes/admin/server-backups';
import { index as storage } from '@/routes/admin/storage';
import { index as storageCapabilities } from '@/routes/admin/storage-capabilities';
import { index as ceph } from '@/routes/admin/ceph';
import { index as san } from '@/routes/admin/san';
import { index as networkStorages } from '@/routes/admin/network-storages';
import { index as nodePools } from '@/routes/admin/node-pools';
import { index as maintenanceWindows } from '@/routes/admin/maintenance-windows';
import { index as nodeUpdates } from '@/routes/admin/node-updates';
import { index as notices } from '@/routes/admin/notices';
import { index as tasks } from '@/routes/admin/tasks';
import { index as activity } from '@/routes/admin/activity';
import { index as errors, show as showError } from '@/routes/admin/errors';
import { adopt } from '@/routes/admin/servers';
import { index as servers } from '@/routes/admin/servers';
import { index as reportsIndex } from '@/routes/admin/reports';
import {
    create as planBulkOperation,
    index as bulkOperations,
    show as showBulkOperation,
} from '@/routes/admin/bulk-operations';
export const screenLinks = {
    bulkOperations: () => bulkOperations(),
    showBulkOperation: (uuid: string) => showBulkOperation(uuid),
    /** The plan for moving every server off a node. */
    emptyNode: (node: string) =>
        planBulkOperation({ query: { kind: 'move', node } }),
    /** The plan for moving every disk off a storage of a node. */
    emptyStorage: (node: string, storage: string) =>
        planBulkOperation({
            query: { kind: 'move_disk', node, source_storage: storage },
        }),
    createBatch: () => createBatch(),
    showBatch: (uuid: string) => showBatch(uuid),
    serverTasks: (uuid: string) =>
        showServer(uuid, { query: { tab: 'tasks' } }),
    packages: () => packages(),
    placementGroups: () => placementGroups(),
    showCluster: (uuid: string) => showCluster(uuid),
    showNode: (uuid: string) => showNode(uuid),
    showServer: (uuid: string) => showServer(uuid),
    appearanceSettings: () => appearanceSettings(),
    help: () => help(),
    apps: () => apps(),
    administrators: () => administrators(),
    /** Themes are chosen and managed on the appearance page. */
    themes: () => themes(),
    extensions: () => extensions(),
    energy: () => energy(),
    devices: (node?: string | null) => devices({ query: node ? { node } : {} }),
    extension: (key: string) => extension(key),
    extensionDevice: (key: string, device: string) =>
        extensionDevice([key, device]),
    systemHealth: () => systemHealth(),
    updates: () => updates(),
    backupTargets: () => backupTargets(),
    panelBackups: () => panelBackups(),
    panelBackupDownload: (uuid: string) => panelBackupDownload(uuid),
    panelBackupPreview: (uuid: string) => panelBackupPreview(uuid),
    panelBackupSettings: () => panelSettingsPage('backups'),
    /** The mail server or a remote target of panel backups, for Owners. */
    connection: (
        name:
            | 'mail'
            | 's3'
            | 'sftp'
            | 'smb'
            | 'google'
            | 'telegram'
            | 'discord'
            | 'webhook',
    ) => connection(name),
    billingSystems: () => billingSystems(),
    locations: () => locations(),
    createServer: () => createServer(),
    notificationsSettings: () => notificationsSettings(),
    profileSettings: () => profileSettings(),
    dashboard: () => dashboard(),
    clusters: () => clusters(),
    ipPools: () => ipPools(),
    drifts: () => drifts(),
    nodeUpdates: (query?: { cluster?: string; node?: string }) =>
        nodeUpdates(query ? { query } : undefined),
    maintenanceWindows: (node?: string) =>
        maintenanceWindows(node ? { query: { node } } : undefined),
    /** The physical disks of all nodes, or of one. */
    disks: (node?: string) => disks(node ? { query: { node } } : undefined),
    networkStorages: (cluster?: string) =>
        networkStorages(cluster ? { query: { cluster } } : undefined),
    /** The backups of all servers. */
    allServerBackups: () => allServerBackups(),
    /** The backup and replication jobs of Proxmox, and the panel's own. */
    backupJobs: () => backupJobs(),
    /** Every storage: of all clusters, of one, or of one node. */
    storage: (query?: { cluster?: string; node?: string }) =>
        storage(query ? { query } : undefined),
    storageCapabilities: () => storageCapabilities(),
    /** The Ceph cluster of a cluster, or the first one with a problem. */
    ceph: (cluster?: string) =>
        ceph(cluster ? { query: { cluster } } : undefined),
    /** The SAN LUNs of all clusters, or of one. */
    san: (cluster?: string) =>
        san(cluster ? { query: { cluster } } : undefined),
    serverBackups: (uuid: string) =>
        showServer(uuid, { query: { tab: 'snapshots' } }),
    nodePools: (node?: string) =>
        nodePools(node ? { query: { node } } : undefined),
    activity: () => activity(),
    notices: () => notices(),
    tasks: () => tasks(),
    /** Every task of one server on the Tasks page. */
    allServerTasks: (server: string) => tasks({ query: { server } }),
    errors: () => errors(),
    showError: (uuid: string) => showError(uuid),
    adopt: () => adopt(),
    servers: () => servers(),
    reportsIndex: () => reportsIndex(),
} as const;

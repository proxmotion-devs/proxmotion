import { dashboard, help } from '@/routes/admin';
import {
    index as servers,
    show as server,
    create,
} from '@/routes/admin/servers';
import { index as clusters, show as cluster } from '@/routes/admin/clusters';
import { show as node } from '@/routes/admin/nodes';
import { index as pools, show as pool } from '@/routes/admin/ip-pools';
import { index as locations } from '@/routes/admin/locations';
import { index as packages } from '@/routes/admin/packages';
import { index as templates } from '@/routes/admin/os-templates';
import { index as apps } from '@/routes/admin/apps';
import { index as users } from '@/routes/admin/users';
import { edit as themes } from '@/routes/appearance';
import { index as devices } from '@/routes/admin/devices';
import { index as energy } from '@/routes/admin/energy';
import { index as extensions } from '@/routes/admin/extensions';
import { index as updates } from '@/routes/admin/updates';
import { index as panelBackups } from '@/routes/admin/panel-backups';
import { index as settings, edit } from '@/routes/admin/settings';
import { index as reports } from '@/routes/admin/reports';
import { index as notices } from '@/routes/admin/notices';
import { index as tasks } from '@/routes/admin/tasks';
import { index as activity } from '@/routes/admin/activity';
import { index as drifts } from '@/routes/admin/drifts';
import { index as maintenanceWindows } from '@/routes/admin/maintenance-windows';
import { index as disks } from '@/routes/admin/node-disks';
import { index as backupJobs } from '@/routes/admin/backup-jobs';
import { index as serverBackups } from '@/routes/admin/server-backups';
import { index as storage } from '@/routes/admin/storage';
import { index as storageCapabilities } from '@/routes/admin/storage-capabilities';
import { index as ceph } from '@/routes/admin/ceph';
import { index as san } from '@/routes/admin/san';
import { index as networkStorages } from '@/routes/admin/network-storages';
import { index as nodePools } from '@/routes/admin/node-pools';
import { index as nodeUpdates } from '@/routes/admin/node-updates';
import { index as placements } from '@/routes/admin/placement-groups';
import { index as dns } from '@/routes/admin/dns-providers';
import { index as firewalls } from '@/routes/admin/firewall-rulesets';
import { index as billing } from '@/routes/admin/billing-systems';
import { SETTINGS_CATEGORIES } from '@/lib/settingsCategories';
import type { ServerStatus } from '@/types/admin';

const pages = {
    dashboard,
    help,
    servers,
    create,
    clusters,
    pools,
    locations,
    packages,
    templates,
    apps,
    users,
    themes,
    extensions,
    devices,
    energy,
    updates,
    'panel-backups': panelBackups,
    settings,
    reports,
    notices,
    tasks,
    activity,
    drifts,
    'node-updates': nodeUpdates,
    'maintenance-windows': maintenanceWindows,
    disks,
    'node-pools': nodePools,
    'network-storages': networkStorages,
    san,
    ceph,
    'server-backups': serverBackups,
    'backup-jobs': backupJobs,
    'storage-capabilities': storageCapabilities,
    storage,
    placements,
    dns,
    firewalls,
    billing,
};
const labels = {
    server: 'Servers',
    cluster: 'Clusters',
    node: 'Nodes',
    location: 'Locations',
    pool: 'IP pools',
    package: 'Packages',
    template: 'OS templates',
    app: 'Apps',
    user: 'Administrators',
    page: 'Pages',
};
type Kind = keyof typeof labels;
type RecordItem = { key: string; label: string; context?: string | null };
type ServerItem = RecordItem & {
    vmid: number;
    node: string | null;
    address: string | null;
    status: ServerStatus;
};
export type SearchGroup = (
    | { type: 'server'; items: ServerItem[] }
    | { type: Exclude<Kind, 'server'>; items: RecordItem[] }
) & { has_more: boolean };

const lists = {
    location: locations,
    package: packages,
    template: templates,
    app: apps,
    user: users,
};
function destination(type: Kind, key: string) {
    if (type === 'page') {
        if (Object.hasOwn(pages, key))
            return pages[key as keyof typeof pages]();
        const category = SETTINGS_CATEGORIES.find(
            (c) => 'settings.' + c.key === key,
        );
        return category ? edit(category.key) : null;
    }
    if (!/^[a-z0-9_-]+$/i.test(key)) return null;
    switch (type) {
        case 'server':
            return server(key);
        case 'node':
            return node(key);
        case 'cluster':
            return cluster(key);
        case 'pool':
            return pool(key);
        default:
            return lists[type]({ query: { focus: key } });
    }
}

export function searchGroups(groups: SearchGroup[]) {
    let position = 0;
    return groups.flatMap((group) => {
        if (!Object.hasOwn(labels, group.type)) return [];
        const items = group.items.flatMap((record, i) => {
            const href = destination(group.type, record.key);
            if (!href) return [];
            const guest = group.type === 'server' ? group.items[i] : null;
            return [
                {
                    key: record.key,
                    label: record.label,
                    href,
                    position: position++,
                    status: guest?.status,
                    context: guest
                        ? [guest.address, 'VMID ' + guest.vmid, guest.node]
                              .filter(Boolean)
                              .join(' · ')
                        : record.context,
                },
            ];
        });
        const more = {
            ...lists,
            cluster: clusters,
            pool: pools,
            node: clusters,
            server: null,
            page: null,
        }[group.type];
        return items.length
            ? [
                  {
                      type: group.type,
                      title: labels[group.type],
                      items,
                      more: group.has_more && more ? more() : null,
                  },
              ]
            : [];
    });
}
export type SearchOption = ReturnType<
    typeof searchGroups
>[number]['items'][number];

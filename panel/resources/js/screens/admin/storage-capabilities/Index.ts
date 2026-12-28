import { computed } from 'vue';

export type StorageCapability = {
    cluster: { uuid: string; name: string };
    name: string;
    type: string;
    shared: boolean;
    volume_chains: boolean;
    nodes: string[];
    capabilities: {
        /** Added to Proxmox by a storage plugin the panel does not know. */
        plugin: boolean;
        disks: boolean;
        containers: boolean;
        templates: boolean;
        /** `qcow2`: only for disks in that format. */
        linked_clones: 'yes' | 'qcow2' | 'no';
        snapshots: 'yes' | 'qcow2' | 'no';
        rollback: 'any' | 'newest' | null;
        grows_with_snapshots: boolean;
        offline_copies: 'raw' | 'same' | null;
        backups: boolean;
        isos: boolean;
        archives: boolean;
        imports: boolean;
        snippets: boolean;
    };
};

export type Props = { storages: StorageCapability[] };

const linkedClones = {
    yes: 'Linked clones',
    qcow2: 'Linked clones of qcow2 templates',
    no: 'No linked clones: every server is a full copy',
};

function disks({ capabilities }: StorageCapability): string[] {
    if (capabilities.disks && capabilities.plugin) {
        return [
            'Added by a storage plugin. The panel does not know what else it can do, so every server is a full copy and there are no snapshots.',
        ];
    }

    return capabilities.disks
        ? [
              capabilities.templates
                  ? 'Can hold OS templates'
                  : 'Cannot hold OS templates',
              linkedClones[capabilities.linked_clones],
              capabilities.offline_copies === 'raw'
                  ? 'A stopped server can move to LVM-thin and file storages'
                  : 'A stopped server can move only to the same type of storage',
          ]
        : [];
}

function snapshots({ capabilities, type }: StorageCapability): string[] {
    if (!capabilities.disks) {
        return [];
    }
    if (capabilities.snapshots === 'no') {
        return type === 'lvm'
            ? [
                  'No snapshots',
                  'Proxmox can take them once Allow Snapshots as Volume-Chain is on for the storage, a technology preview.',
              ]
            : ['No snapshots'];
    }

    return [
        capabilities.snapshots === 'yes'
            ? 'Snapshots'
            : 'Snapshots of qcow2 disks',
        capabilities.rollback === 'newest'
            ? 'Only the newest can be rolled back to'
            : 'Any of them can be rolled back to',
        capabilities.grows_with_snapshots
            ? 'Disks can grow while there are any'
            : 'Disks cannot grow while there are any',
        ...(type === 'lvm'
            ? ['Every snapshot takes as much room as the whole disk']
            : []),
    ];
}

const contents = {
    disks: 'VM disks',
    containers: 'Containers',
    backups: 'Backups',
    isos: 'ISO images',
    archives: 'Container templates',
    imports: 'Disk images to import',
    snippets: 'Snippets',
} as const;

/** What each storage can be used for, as short lines (English keys). */
export function useStorageCapabilities(props: Readonly<Props>) {
    return {
        rows: computed(() =>
            props.storages.map((storage) => ({
                ...storage,
                key: [
                    storage.cluster.uuid,
                    storage.name,
                    ...storage.nodes,
                ].join('/'),
                disks: disks(storage),
                snapshots: snapshots(storage),
                holds: (Object.keys(contents) as (keyof typeof contents)[])
                    .filter((content) => storage.capabilities[content])
                    .map((content) => contents[content]),
            })),
        ),
    };
}

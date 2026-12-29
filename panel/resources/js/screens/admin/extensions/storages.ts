import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { percentage } from '@/lib/format';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { storages as storagesRoute } from '@/routes/admin/extensions/devices';
import type { StatusTone } from '@/types/admin';

/** A storage of Proxmox that lies on a device (docs/adr/0109 §16). */
export type DeviceStorage = {
    id: number;
    name: string;
    type: 'nfs' | 'cifs';
    server: string | null;
    target: string | null;
    cluster: string;
    /** Chosen by an administrator: Proxmox uses another address. */
    chosen: boolean;
    state: 'reachable' | 'unreachable' | 'disabled' | 'missing' | 'unknown';
    /** Nodes that lost it. */
    unreachable: string[];
    total_bytes: number | null;
    used_bytes: number | null;
    servers: number;
    backups: number;
    /** Enabled backup jobs of Proxmox that write to it. */
    jobs: number;
};

export type DeviceStorageChoice = {
    id: number;
    label: string;
    chosen: boolean;
};

export type DeviceStoragesProps = {
    /** Key of the extension. */
    extension: string;
    /** Uuid of the device. */
    device: string;
    storages: DeviceStorage[];
    /** Null for administrators who may not change them. */
    choices: DeviceStorageChoice[] | null;
};

const states: Record<
    DeviceStorage['state'],
    { label: string; tone: StatusTone }
> = {
    reachable: { label: 'Reachable', tone: 'success' },
    unreachable: { label: 'Not reachable', tone: 'danger' },
    disabled: { label: 'Disabled', tone: 'neutral' },
    missing: { label: 'Missing', tone: 'warning' },
    unknown: { label: 'Not reported', tone: 'neutral' },
};
const protocols = { nfs: 'NFS', cifs: 'SMB/CIFS' };

/** The network storages of Proxmox on a device, and choosing more of them. */
export function useDeviceStorages(props: Readonly<DeviceStoragesProps>) {
    const editing = ref(false);
    const form = useForm({ storages: [] as number[] });
    useUnsavedChanges(() => editing.value && form.isDirty);

    return {
        editing,
        form,
        rows: computed(() =>
            props.storages.map((storage) => ({
                ...storage,
                protocol: protocols[storage.type],
                badge: states[storage.state],
                percent: percentage(storage.used_bytes, storage.total_bytes),
            })),
        ),
        edit: () => {
            form.defaults({
                storages: (props.choices ?? [])
                    .filter((choice) => choice.chosen)
                    .map((choice) => choice.id),
            });
            form.reset();
            form.clearErrors();
            editing.value = true;
        },
        toggle: (id: number, on: boolean) => {
            form.storages = on
                ? [...form.storages.filter((item) => item !== id), id]
                : form.storages.filter((item) => item !== id);
        },
        save: () => {
            if (form.processing) return;
            form.submit(storagesRoute([props.extension, props.device]), {
                preserveScroll: true,
                onSuccess: () => {
                    editing.value = false;
                },
            });
        },
    };
}

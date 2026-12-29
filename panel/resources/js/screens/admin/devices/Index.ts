import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive } from 'vue';
import { healthLabel } from '@/lib/storageHealth';
import { index } from '@/routes/admin/devices';
import type { Option, Paginated, StorageHealth } from '@/types/admin';
import {
    statuses,
    type DeviceComponent,
    type DeviceMetric,
    type DeviceStatus,
    type ExtensionDevice,
} from '../extensions/devices';

export type DeviceSummary = Pick<
    ExtensionDevice,
    'uuid' | 'name' | 'is_enabled' | 'status' | 'health' | 'read_at'
> & { extension_key: string };

export type HardwareDevice = Omit<DeviceSummary, 'extension_key'> & {
    extension_key: string | null;
    parts: Pick<DeviceComponent, 'label' | 'health' | 'problem'>[];
    metrics: Pick<DeviceMetric, 'label' | 'value' | 'unit'>[];
};

export type ListedDevice = DeviceSummary & {
    extension: string;
    node: string | null;
    location: string | null;
    responsible: string | null;
};

export type Props = {
    devices: Paginated<ListedDevice>;
    filters: {
        search: string | null;
        extension: string | null;
        node: string | null;
        health: StorageHealth | null;
        status: DeviceStatus | 'paused' | null;
    };
    extensions: Option[];
    nodes: Option[];
};

export function useDevices(props: Readonly<Props>) {
    const form = reactive<Record<keyof Props['filters'], string>>({
        search: props.filters.search ?? '',
        extension: props.filters.extension ?? '',
        node: props.filters.node ?? '',
        health: props.filters.health ?? '',
        status: props.filters.status ?? '',
    });
    const filters = computed(() => [
        {
            key: 'extension' as const,
            label: 'Extension',
            options: [
                { value: '', label: trans('All extensions') },
                ...props.extensions,
            ],
        },
        {
            key: 'health' as const,
            label: 'Health',
            options: [
                { value: '', label: trans('All health states') },
                ...Object.entries(healthLabel).map(([value, label]) => ({
                    value,
                    label: trans(label),
                })),
            ],
        },
        {
            key: 'status' as const,
            label: 'Reading status',
            options: [
                { value: '', label: trans('All reading statuses') },
                ...Object.entries(statuses).map(([value, { label }]) => ({
                    value,
                    label: trans(label),
                })),
                { value: 'paused', label: trans('Paused') },
            ],
        },
        {
            key: 'node' as const,
            label: 'Node',
            options: [{ value: '', label: trans('All nodes') }, ...props.nodes],
        },
    ]);
    const apply = () =>
        router.visit(
            index({
                query: Object.fromEntries(
                    Object.entries(form)
                        .map(([key, value]) => [key, value.trim()])
                        .filter(([, value]) => value !== ''),
                ),
            }),
            { preserveScroll: true, preserveState: true },
        );

    return { form, filters, apply };
}

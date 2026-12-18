import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { optionalNumber } from '@/lib/forms';
import type { OptionalNumber } from '@/lib/forms';
import type { ResourceOptions, ResourceValues } from '@/types/admin';
import { resources as action } from '@/routes/admin/servers';
export type ServerResourcesProps = {
    server: string;
    options: ResourceOptions;
    disabled?: boolean;
};
/**
 * Upgrade or downgrade a server: choose a package (its values fill the form)
 * or enter custom resources. The disk only grows.
 */
export function useServerResources(props: Readonly<ServerResourcesProps>) {
    const server = props.server;
    const blocked = () => props.disabled || props.server !== server;

    const open = ref(false);

    const fromResources = (resources: ResourceValues) => ({
        cpu_cores: resources.cpu_cores,
        memory_mib: resources.memory_mib,
        disk_gib: resources.disk_gib,
        ipv4_count: resources.ipv4_count,
        ipv6_count: resources.ipv6_count,
        port_speed_mbps: (resources.port_speed_mbps ?? '') as OptionalNumber,
        traffic_gb: (resources.traffic_gb ?? '') as OptionalNumber,
        cpu_limit: (resources.cpu_limit ?? '') as OptionalNumber,
        cpu_units: (resources.cpu_units ?? '') as OptionalNumber,
        disk_mb_s: (resources.disk_mb_s ?? '') as OptionalNumber,
        disk_iops: (resources.disk_iops ?? '') as OptionalNumber,
        snapshot_slots: resources.snapshot_slots,
        backup_slots: resources.backup_slots,
    });

    const form = useForm({
        package: props.options.current.package as string | null,
        ...fromResources(props.options.current),
        reboot: false,
    });

    const packageOptions = computed(() => [
        { value: '', label: trans('Custom resources') },
        ...props.options.packages,
    ]);

    // Choosing a package fills in its values; they can still be adjusted.
    const choosePackage = (uuid: string | null) => {
        form.package = uuid;
        const chosen = props.options.packages.find((p) => p.value === uuid);

        if (chosen) {
            Object.assign(form, fromResources(chosen));
        }
    };

    const smallerDisk = computed(
        () => Number(form.disk_gib) < props.options.current.disk_gib,
    );

    const openDialog = () => {
        form.defaults({
            package: props.options.current.package,
            ...fromResources(props.options.current),
            reboot: false,
        });
        form.reset();
        form.clearErrors();
        open.value = true;
    };

    const submit = () => {
        if (blocked() || form.processing) return;
        form.transform((data) => ({
            ...data,
            port_speed_mbps: optionalNumber(data.port_speed_mbps),
            traffic_gb: optionalNumber(data.traffic_gb),
            cpu_limit: optionalNumber(data.cpu_limit),
            cpu_units: optionalNumber(data.cpu_units),
            disk_mb_s: optionalNumber(data.disk_mb_s),
            disk_iops: optionalNumber(data.disk_iops),
        })).submit(action(server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };
    return {
        open,
        form,
        packageOptions,
        choosePackage,
        smallerDisk,
        openDialog,
        submit,
    };
}

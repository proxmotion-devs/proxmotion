import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { dismiss as dismissAlert } from '@/routes/admin/dashboard/attention';
import { destroy } from '@/routes/admin/node-disks';
import type { AlertItem, TasksQuery } from '@/types/dashboard';
import type { NodeDisk, SetupProgress } from '@/types/admin';
import { index as billingSystems } from '@/routes/admin/billing-systems';
import { index as clusters } from '@/routes/admin/clusters';
import { index as ipPools } from '@/routes/admin/ip-pools';
import { index as locations } from '@/routes/admin/locations';
import { index as osTemplates } from '@/routes/admin/os-templates';
import { index as packages } from '@/routes/admin/packages';
export function useSetupSteps(props: { readonly setup: SetupProgress }) {
    const steps = computed(() => [
        {
            done: props.setup.locations,
            href: locations(),
            title: 'Add a location',
            detail: 'A data centre or region. Clusters, IP pools and servers belong to a location.',
        },
        {
            done: props.setup.clusters,
            href: clusters(),
            title: 'Connect a Proxmox cluster or node',
            detail: 'Enter the API host and an API token, then run Check permissions on the cluster page.',
        },
        {
            done: props.setup.ip_pools,
            href: ipPools(),
            title: 'Create an IP pool',
            detail: 'The addresses servers get, with gateway, bridge and network model.',
        },
        {
            done: props.setup.os_templates,
            href: osTemplates(),
            title: 'Add OS templates',
            detail: 'Build a template from an ISO in Proxmox, sync the cluster and add it here.',
        },
        {
            done: props.setup.packages,
            href: packages(),
            title: 'Create packages',
            detail: 'The plans you sell: CPU, memory, disk, addresses and limits.',
        },
        {
            done: props.setup.billing_systems,
            href: billingSystems(),
            title: 'Connect a billing system',
            detail: 'Create an API token for WHMCS or WISECP and install the module there.',
        },
    ]);
    return steps;
}
export const dismissDashboardAlerts = (alerts: AlertItem[]) => {
    const [first, ...rest] = alerts;

    if (first !== undefined) {
        router.post(
            dismissAlert(first.key).url,
            {},
            {
                preserveScroll: true,
                onSuccess: () => dismissDashboardAlerts(rest),
            },
        );
    }
};

export function useRecentTasks(props: { readonly query?: TasksQuery }) {
    /** The most tasks "Show more" lists (Overview::MAX_TASKS). */
    const MAX_TASKS = 150;
    const STEP = 15;

    const loading = ref(false);

    /** Reads the tasks again with other filters or more of them. */
    const load = (changes: Partial<TasksQuery>) => {
        const query = { ...props.query, ...changes } as TasksQuery;
        router.reload({
            only: ['recentTasks', 'tasksQuery'],
            data: {
                tasks_source: query.source ?? '',
                tasks_status: query.status ?? '',
                tasks_limit: query.limit,
            },
            onStart: () => (loading.value = true),
            onFinish: () => (loading.value = false),
        });
    };

    return { load, loading, MAX_TASKS, STEP };
}
export function forgetMissingDisk(disk: NodeDisk, finish: () => void) {
    if (disk.is_present) {
        finish();
        return;
    }
    router.visit(destroy(disk.id), { preserveScroll: true, onFinish: finish });
}

import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { usePermissions } from '@/composables/usePanelContext';
import { usePendingVisit } from '@/lib/pendingVisit';
import { formatServerField, serverFieldLabel } from '@/lib/serverFields';
import { backupSchedule, reinstallLimit } from '@/routes/admin/servers';
import { reset as resetLimits } from '@/routes/admin/servers/limits';
import type { ServerLimits } from '@/types/admin';

export type ServerLimitsProps = {
    server: string;
    limits: ServerLimits;
    /** No operation can be started on the VM now. */
    disabled?: boolean;
};

/** Every limit of a server next to its package's (docs/adr/0090). */
export function useServerLimits(props: Readonly<ServerLimitsProps>) {
    const server = props.server;
    const { can } = usePermissions();
    const { pending, busy, visit } = usePendingVisit();
    const open = ref(false);
    const form = useForm({});

    const rows = computed(() =>
        props.limits.rows.map((row) => ({
            key: row.key,
            label: serverFieldLabel(row.key),
            value: formatServerField(row.key, row.value),
            packageValue:
                props.limits.package === null
                    ? '—'
                    : formatServerField(row.key, row.package),
            custom: row.source === 'custom',
            sourceLabel:
                row.source === 'custom' ? 'Custom' : 'From the package',
            // These two follow the package until the server has its own.
            canFollow:
                row.source === 'custom' &&
                ((row.key === 'reinstall_limit' && can('servers.limits')) ||
                    (row.key === 'backup_schedule' &&
                        can('servers.backups.schedule'))),
        })),
    );

    const follow = (key: string) => {
        if (key === 'reinstall_limit') {
            visit(key, reinstallLimit(server), {
                data: {
                    custom: false,
                    reinstall_limit: null,
                    reinstall_period_days: null,
                },
            });
        } else if (key === 'backup_schedule') {
            visit(key, backupSchedule(server), { data: { schedule: null } });
        }
    };

    const canReset = computed(
        () =>
            props.limits.can_reset &&
            [
                'servers.resources.cpu',
                'servers.resources.memory',
                'servers.resources.disk',
                'servers.resources.traffic',
                'servers.resources.package',
            ].every(can),
    );

    const reset = () => {
        if (!canReset.value || props.disabled || form.processing) return;
        form.submit(resetLimits(server), {
            preserveScroll: true,
            onFinish: () => (open.value = false),
        });
    };

    return { rows, follow, pending, busy, open, form, canReset, reset };
}

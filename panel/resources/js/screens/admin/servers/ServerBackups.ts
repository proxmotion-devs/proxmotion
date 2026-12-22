import { router, useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch, onBeforeUnmount } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import { download, exportCopy } from '@/routes/admin/servers/backups';
import { useDateTime } from '@/composables/useDateTime';
import {
    BACKUP_SCHEDULE_LABELS,
    backupScheduleOptions,
} from '@/lib/backupSchedules';
import type { BackupSchedule } from '@/lib/backupSchedules';
import { formatBytes, formatDateTime as formatInZone } from '@/lib/format';
import { confirmsHostname } from '@/lib/hostname';
import { backupSchedule as scheduleRoute } from '@/routes/admin/servers';
import {
    destroy as destroyRoute,
    restore as restoreRoute,
    store as storeRoute,
} from '@/routes/admin/servers/backups';
import type { ServerBackup, ServerBackups } from '@/types/admin';

export type ServerBackupsProps = {
    server: string;
    hostname: string;
    backups: ServerBackups;
    /** A backup task is queued or running. */
    busy?: boolean;
    disabled?: boolean;
    /** Backups kept after a termination (docs/adr/0051 §6): they can only be deleted. */
    terminated?: boolean;
};
/**
 * Backups of a server made by vzdump on a backup storage (docs/adr/0051
 * §4), next to its snapshots. Taking, restoring and deleting are tasks;
 * the list follows once they succeeded. A restore is confirmed by typing
 * the hostname, like a reinstall.
 */
export function useServerBackups(props: Readonly<ServerBackupsProps>) {
    const server = props.server;
    const blocked = () =>
        props.server !== server || props.disabled || props.busy;

    const { formatDateTime } = useDateTime();

    const items = computed(() => props.backups.items);
    const destinations = ref<Record<string, string>>({});
    const { pending, visit } = usePendingVisit();
    const copying = computed(() =>
        items.value.some((b) =>
            b.exports?.some((e) => ['queued', 'running'].includes(e.status)),
        ),
    );
    let timer: ReturnType<typeof setInterval> | undefined;
    watch(
        copying,
        (active) => {
            clearInterval(timer);
            if (active)
                timer = setInterval(
                    () => router.reload({ only: ['backups'] }),
                    5000,
                );
        },
        { immediate: true },
    );
    onBeforeUnmount(() => clearInterval(timer));
    const transfer = (backup: string, copy: boolean, id?: string) => {
        if (blocked() || props.terminated) return;
        const params = { server, backup };
        if (copy) {
            const target = destinations.value[backup];
            if (target)
                visit('copy' + backup, exportCopy(params), {
                    data: { target },
                });
        } else {
            visit(id ?? backup, download(params), {
                data: id ? { export: id } : {},
            });
        }
    };
    const statusLabels = {
        queued: 'Queued',
        running: 'Running',
        completed: 'Completed',
        failed: 'Failed',
        deleted: 'Deleted',
    };
    const full = computed(
        () =>
            items.value.length >= props.backups.slots &&
            !props.backups.replaces,
    );
    const replacement = ref<ServerBackups['replaces']>(null);
    const warning = computed(() => {
        const backup = replacement.value;
        return backup
            ? trans(
                  'The oldest scheduled backup, :label (:time), will be deleted first. It will be lost even if the new backup fails.',
                  {
                      label: backup.label ?? backup.id,
                      time: formatDateTime(backup.created_at),
                  },
              )
            : null;
    });
    const stale = computed(
        () => replacement.value?.id !== props.backups.replaces?.id,
    );
    const takeForm = useForm({
        label: '',
        confirm_replacement: null as string | null,
    });
    const taking = ref(false);

    const openTake = () => {
        replacement.value = props.backups.replaces;
        takeForm.reset();
        takeForm.confirm_replacement = replacement.value?.id ?? null;
        takeForm.clearErrors();
        taking.value = true;
    };

    const take = () => {
        if (
            blocked() ||
            props.terminated ||
            full.value ||
            stale.value ||
            props.backups.unavailable !== null ||
            takeForm.processing
        )
            return;
        takeForm.submit(storeRoute(props.server), {
            preserveScroll: true,
            onSuccess: () => (taking.value = false),
        });
    };

    // Scheduled backups (docs/adr/0051 §6): the server's own schedule, or '' for its package's.
    const page = usePage();
    const schedule = computed(() => props.backups.schedule);
    const nextScheduled = computed(() => {
        const { next_at, timezone } = schedule.value;
        return next_at
            ? trans('Next scheduled backup: :time', {
                  time: formatInZone(next_at, page.props.locale, timezone),
              })
            : null;
    });
    const scheduleForm = useForm({ schedule: '' as BackupSchedule | '' });
    const scheduling = ref(false);

    const scheduleOptions = computed(() => [
        {
            value: '' as BackupSchedule | '',
            label:
                schedule.value.package === null
                    ? trans('No scheduled backups (no package)')
                    : trans("Package's: :schedule", {
                          schedule: trans(
                              BACKUP_SCHEDULE_LABELS[schedule.value.package],
                          ),
                      }),
        },
        ...backupScheduleOptions(),
    ]);

    const openSchedule = () => {
        scheduleForm.defaults({ schedule: schedule.value.own ?? '' });
        scheduleForm.reset();
        scheduleForm.clearErrors();
        scheduling.value = true;
    };

    const saveSchedule = () => {
        if (
            props.server !== server ||
            props.disabled ||
            props.terminated ||
            scheduleForm.processing
        )
            return;
        scheduleForm
            .transform((data) => ({
                schedule: data.schedule === '' ? null : data.schedule,
            }))
            .submit(scheduleRoute(props.server), {
                preserveScroll: true,
                onSuccess: () => (scheduling.value = false),
            });
    };
    const restoreForm = useForm({ confirm_hostname: '' });
    const restoring = ref<ServerBackup | null>(null);
    const restoreOpen = computed({
        get: () => restoring.value !== null,
        set: (open: boolean) => {
            if (!open) {
                restoring.value = null;
            }
        },
    });

    const startRestore = (backup: ServerBackup) => {
        restoreForm.reset();
        restoreForm.clearErrors();
        restoring.value = backup;
    };

    const restore = () => {
        const backup = restoring.value;

        if (
            backup &&
            !blocked() &&
            !props.terminated &&
            !restoreForm.processing &&
            confirmsHostname(restoreForm.confirm_hostname, props.hostname) &&
            items.value.some((item) => item.id === backup.id && item.restorable)
        ) {
            restoreForm.submit(
                restoreRoute({ server: props.server, backup: backup.id }),
                {
                    preserveScroll: true,
                    onSuccess: () => (restoring.value = null),
                },
            );
        }
    };

    const remove = (id: string, finish: () => void) => {
        if (blocked() || !items.value.some((item) => item.id === id))
            return finish();
        router.visit(destroyRoute({ server, backup: id }), {
            preserveScroll: true,
            onFinish: finish,
        });
    };
    return {
        items,
        full,
        pending,
        destinations,
        transfer,
        statusLabels,
        warning,
        stale,
        nextScheduled,
        takeForm,
        taking,
        openTake,
        take,
        schedule,
        scheduleForm,
        scheduling,
        scheduleOptions,
        openSchedule,
        saveSchedule,
        restoreForm,
        restoring,
        restoreOpen,
        startRestore,
        restore,
        formatDateTime,
        formatBytes,
        BACKUP_SCHEDULE_LABELS,
        confirmsHostname,
        remove,
    };
}

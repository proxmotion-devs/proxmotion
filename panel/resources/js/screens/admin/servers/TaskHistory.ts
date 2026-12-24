import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch, readonly } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { formatServerField, serverFieldLabel } from '@/lib/serverFields';
import { TASK_STATUS_LABELS, TASK_TYPE_LABELS } from '@/lib/taskTypes';
import { cancel, fail } from '@/routes/admin/tasks';
import type {
    TaskProgress,
    TaskStatus,
    TaskType,
    StatusTone,
} from '@/types/admin';

type History = Readonly<{ tasks: readonly TaskProgress[] }>;

// Read-only projection of the page's existing tasks. Never starts a poll.
export function useServerFailure(props: History) {
    const { formatDateTime } = useDateTime();
    const RETRIED: TaskType[] = ['terminate', 'reinstall'];

    const latest = computed(() => props.tasks[0] ?? null);
    const failed = computed(() =>
        latest.value?.status === 'failed' ? latest.value : null,
    );
    const retried = computed<TaskType>(() =>
        latest.value && RETRIED.includes(latest.value.type)
            ? latest.value.type
            : 'create',
    );

    const headline = computed(() => {
        if (failed.value === null) {
            return trans(
                'No task is running, but the server is still marked as busy.',
            );
        }

        switch (failed.value.type) {
            case 'create':
                return trans('Creating the server failed.');
            case 'reinstall':
                return trans('The reinstall failed.');
            case 'terminate':
                return trans('Deleting the server failed.');
            default:
                return trans(':task failed.', {
                    task: trans(TASK_TYPE_LABELS[failed.value.type]),
                });
        }
    });

    const retryHint = computed(() => {
        switch (retried.value) {
            case 'reinstall':
                return trans(
                    'Retry starts the reinstall again; what is already done is kept.',
                );
            case 'terminate':
                return trans(
                    'Retry starts the deletion again; what is already done is kept.',
                );
            default:
                return trans(
                    'Retry starts the creation again; what is already done is kept.',
                );
        }
    });

    return { failed, headline, retryHint, formatDateTime };
}

export function useServerTaskAnnouncements(props: History) {
    const announcement = ref('');
    const seen = new Map<string, TaskStatus>();
    let ready = false;

    watch(
        () => props.tasks.map((task) => [task.uuid, task.status] as const),
        (statuses) => {
            const changed = statuses.filter(
                ([uuid, status]) => ready && seen.get(uuid) !== status,
            );

            seen.clear();
            statuses.forEach(([uuid, status]) => seen.set(uuid, status));
            ready = true;

            if (changed.length === 0) {
                return;
            }

            announcement.value = changed
                .map(([uuid, status]) => {
                    const task = props.tasks.find((item) => item.uuid === uuid);

                    return trans(':task: :status.', {
                        task: trans(TASK_TYPE_LABELS[task!.type]),
                        status: trans(TASK_STATUS_LABELS[status]),
                    });
                })
                .join(' ');
        },
        { immediate: true },
    );

    return readonly(announcement);
}

const taskStatusTone: Record<TaskStatus, StatusTone> = {
    queued: 'neutral',
    running: 'progress',
    succeeded: 'success',
    failed: 'danger',
};
// What a step's icon shows, in words for screen readers (English keys).
const stepState = (
    task: TaskProgress,
    row: { step: TaskProgress['steps'][number] | null; active: boolean },
): string =>
    row.step?.status === 'done'
        ? 'Done'
        : row.step?.status === 'failed'
          ? 'Failed'
          : row.active
            ? 'Running'
            : task.status === 'failed'
              ? 'Not run'
              : 'Still to come';
const stepLabels: Record<string, string> = {
    clone: 'Clone template',
    create_container: 'Create container',
    configure: 'Configure CPU, memory, network and cloud-init',
    resize: 'Grow disk',
    firewall: 'Enable anti-spoofing firewall',
    start: 'Start',
    stop: 'Stop',
    shutdown: 'Shut down',
    pause: 'Pause (memory kept)',
    resume: 'Resume',
    reboot: 'Reboot',
    set_password: 'Set new root password',
    destroy: 'Delete VM and disks',
    release_ips: 'Release IP addresses',
    adopt: 'Adopt',
    wait_agent: 'Wait for the guest agent',
    addresses: 'Update IP addresses and firewall',
    apply: 'Apply changes',
    guest_addresses: 'Configure additional IP addresses in the server',
    guest_disk: 'Grow the file system in the server',
    guest_provisioned: "Run the template's script in the server",
    guest_hostname: 'Change the hostname in the server',
    guest_ssh_keys: 'Change the SSH keys in the server',
    app_upload: 'Upload the app installer to the server',
    app_start: 'Start the app installer',
    verify: 'Check addresses, gateway, DNS, hostname and disk',
    // Moving a server (docs/adr/0037).
    check: 'Check the server and its VM',
    migrate: 'Move the VM (Proxmox)',
    record: 'Record the new place',
    configure_network: 'Set up the network for the new addresses',
    // Snapshots (docs/adr/0051).
    snapshot: 'Take the snapshot (Proxmox)',
    rollback: 'Roll back to the snapshot (Proxmox)',
    delete_snapshot: 'Delete the snapshot (Proxmox)',
    // Backups (docs/adr/0051 §4).
    delete_oldest_backup: 'Delete the oldest scheduled backup',
    backup: 'Back up the VM (Proxmox)',
    record_backup: 'Record the backup',
    move_disk: 'Move the disk',
    port_speed: 'Set the port speed',
    record_disk: 'Record the new storage',
    prune_backups: 'Delete older scheduled backups',
    restore: 'Restore the backup (Proxmox)',
    delete_backup: 'Delete the backup (Proxmox)',
    delete_backups: "Delete the server's backups",
};
// Custom scripts record their steps as "script:<event>:<name>" at an event and
// "script:<name>" otherwise; names cannot contain ":" (docs/adr/0043).
const stepLabel = (key: string): string =>
    key.startsWith('script:')
        ? trans('Run the script :name in the server', {
              name: key.slice(7).replace(/^[a-z_]+:/, ''),
          })
        : trans(stepLabels[key] ?? key);

// "1 min 52 s", from whole seconds.
const formatDuration = (seconds: number): string => {
    const total = Math.max(0, Math.round(seconds));
    const minutes = Math.floor(total / 60);
    const rest = total % 60;

    if (minutes === 0) {
        return trans(':seconds s', { seconds: String(rest) });
    }

    return rest === 0 || minutes >= 10
        ? trans(':minutes min', { minutes: String(minutes) })
        : trans(':minutes min :seconds s', {
              minutes: String(minutes),
              seconds: String(rest),
          });
};

// How long a finished step took; null for steps recorded without times.
const stepDuration = (step: TaskProgress['steps'][number] | null) => {
    if (!step?.started_at || !step.finished_at || step.status !== 'done') {
        return null;
    }

    const ms = Date.parse(step.finished_at) - Date.parse(step.started_at);

    return Number.isNaN(ms) ? null : formatDuration(ms / 1000);
};

// The remaining time rounded up to whole minutes, which is as exact as an estimate gets.
const remaining = (task: TaskProgress) => {
    const seconds = task.estimate?.remaining_seconds;

    if (
        seconds === undefined ||
        task.status === 'succeeded' ||
        task.status === 'failed'
    ) {
        return null;
    }

    return seconds < 60
        ? trans('Less than a minute left')
        : trans('About :time left', {
              time: formatDuration(Math.ceil(seconds / 60) * 60),
          });
};

const stepRows = (task: TaskProgress) => {
    const done = new Map(task.steps.map((step) => [step.key, step]));
    const keys = [
        ...(task.planned_steps ?? []),
        ...task.steps.map((step) => step.key),
    ];

    const rows = [...new Set(keys)].map((key) => ({
        key,
        step: done.get(key) ?? null,
        duration: stepDuration(done.get(key) ?? null),
        active: false,
    }));

    // One spinner: the step marked running, else the first one not done yet.
    if (task.status === 'running') {
        const active =
            rows.find((row) => row.step?.status === 'running') ??
            rows.find((row) => row.step?.status !== 'done');

        if (active) {
            active.active = true;
        }
    }

    return rows;
};

// How long the whole task took, once it has ended.
const taskDuration = (task: TaskProgress): string | null => {
    const start = Date.parse(task.started_at ?? '');
    const end = Date.parse(task.finished_at ?? '');

    return Number.isNaN(start) || Number.isNaN(end) || end < start
        ? null
        : formatDuration((end - start) / 1000);
};

const actorLabel = (task: TaskProgress): string | null => {
    const details = task.details;

    if (!details) {
        return null;
    }

    return details.actor_type === 'panel'
        ? trans('Started by the panel')
        : details.actor_type === 'api'
          ? trans('Started through the API (:name)', {
                name: details.actor ?? '?',
            })
          : trans('Started by :name', { name: details.actor ?? '?' });
};

export function useServerTaskHistory(props: History) {
    const { formatDateTime } = useDateTime();
    // Where the server was and what the operation was about, then what it changed.
    const taskFacts = (task: TaskProgress) =>
        Object.entries({
            ...task.details?.place,
            ...task.details?.facts,
        }).map(([field, value]) => ({
            field,
            label: serverFieldLabel(field),
            value:
                field === 'backup_taken_at'
                    ? formatDateTime(String(value))
                    : formatServerField(field, value),
        }));
    const taskChanges = (task: TaskProgress) =>
        (task.details?.changes ?? []).map(({ field, from, to }) => ({
            field,
            label: serverFieldLabel(field),
            from: formatServerField(field, from),
            to: formatServerField(field, to),
        }));
    const failing = ref<TaskProgress | null>(null);
    const cancelling = ref<TaskProgress | null>(null);
    const processing = ref(false);
    function allowed(
        target: TaskProgress | null,
        operation: 'fail' | 'cancel',
    ) {
        if (!target) return false;
        const current = props.tasks.find((item) => item.uuid === target.uuid);
        return (
            !!current &&
            current.type === target.type &&
            (current.status === 'queued' || current.status === 'running') &&
            (operation === 'fail'
                ? current.can_fail === true
                : current.can_cancel === true)
        );
    }
    // A refreshed task may have finished while its dialog was open.
    watch(
        () => allowed(failing.value, 'fail'),
        (ok) => {
            if (!ok) failing.value = null;
        },
        { flush: 'sync' },
    );
    watch(
        () => allowed(cancelling.value, 'cancel'),
        (ok) => {
            if (!ok) cancelling.value = null;
        },
        { flush: 'sync' },
    );
    function submit(operation: 'fail' | 'cancel') {
        const choice = operation === 'fail' ? failing : cancelling;
        const target = choice.value;
        if (processing.value || !target || !allowed(target, operation)) return;
        processing.value = true;
        router.visit(
            operation === 'fail' ? fail(target.uuid) : cancel(target.uuid),
            {
                preserveScroll: true,
                onFinish: () => {
                    processing.value = false;
                    if (choice.value === target) choice.value = null;
                },
            },
        );
    }
    const markFailed = () => submit('fail');
    const stopScript = () => submit('cancel');
    return {
        failing,
        cancelling,
        processing,
        markFailed,
        stopScript,
        taskStatusTone,
        stepState,
        stepLabel,
        stepRows,
        remaining,
        taskDuration,
        actorLabel,
        taskFacts,
        taskChanges,
        formatDateTime,
        TASK_STATUS_LABELS,
        TASK_TYPE_LABELS,
    };
}

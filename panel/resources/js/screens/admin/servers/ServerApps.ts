import { router, useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { formatPercent } from '@/lib/format';
import { useDateTime } from '@/composables/useDateTime';
import {
    action as actionRoute,
    cancel as cancelRoute,
    outputs as outputsRoute,
    retry,
    uninstall,
    upgrade as upgradeRoute,
} from '@/routes/admin/app-installations';
import { cancel as cancelRunRoute } from '@/routes/admin/app-runs';
import type {
    AppAction,
    AppInput,
    AppInstallation,
    AppInstallationStatus,
    AppOption,
    AppRun,
    AppRunStatus,
    AppText,
    RevealedAppOutputs,
    StatusTone,
    UnavailableApp,
} from '@/types/admin';
import { apps as action } from '@/routes/admin/servers';

const runBusy = (app: AppInstallation) =>
    app.runs.some((run) => run.status === 'queued' || run.status === 'running');

export const appBusy = (app: AppInstallation) =>
    ['queued', 'installing', 'uninstalling', 'upgrading'].includes(
        app.status,
    ) || runBusy(app);

export type ServerAppsProps = {
    apps: AppInstallation[];
    options: AppOption[];
    /** Apps that do not fit the server, shown greyed out with the reason. */
    unavailable?: UnavailableApp[];
    server: string;
    disabled?: boolean;
    /** What Show details revealed for one of the apps. */
    revealed?: RevealedAppOutputs | null;
};
/**
 * Apps installed on a server (docs/adr/0015) with their progress, their
 * actions, upgrade and uninstall (docs/adr/0016) with the latest runs, and a
 * dialog to install one of the apps that fit the server.
 */
export function useServerApps(props: Readonly<ServerAppsProps>) {
    const server = props.server;

    const current = (app: AppInstallation) =>
        props.apps.find(
            (item) => item.uuid === app.uuid && server === props.server,
        );
    const showOutputs = (app: AppInstallation) =>
        current(app)?.has_outputs &&
        router.visit(outputsRoute(app.uuid), { preserveScroll: true });

    const page = usePage<{ locale: string }>();
    const { formatDateTime } = useDateTime();

    // English keys, translated in the template.
    const statusLabels: Record<AppInstallationStatus, string> = {
        queued: 'Queued',
        installing: 'Installing',
        installed: 'Installed',
        failed: 'Failed',
        uninstalling: 'Uninstalling',
        uninstall_failed: 'Uninstall failed',
        upgrading: 'Upgrading',
        upgrade_failed: 'Upgrade failed',
        removed: 'Removed',
    };
    const statusTone: Record<AppInstallationStatus, StatusTone> = {
        queued: 'neutral',
        installing: 'progress',
        installed: 'success',
        failed: 'danger',
        uninstalling: 'progress',
        uninstall_failed: 'danger',
        upgrading: 'progress',
        upgrade_failed: 'danger',
        removed: 'neutral',
    };
    const runStatusLabels: Record<AppRunStatus, string> = {
        queued: 'Queued',
        running: 'Running',
        succeeded: 'Succeeded',
        failed: 'Failed',
    };
    const runStatusTone: Record<AppRunStatus, StatusTone> = {
        queued: 'neutral',
        running: 'progress',
        succeeded: 'success',
        failed: 'danger',
    };

    const text = (value: AppText | null, fallback: string) =>
        value
            ? ((page.props.locale === 'tr' ? value.tr : null) ?? value.en)
            : fallback;

    const busy = computed(() => props.apps.some(appBusy));

    const defaults = (inputs: AppInput[]) =>
        Object.fromEntries(
            inputs
                .filter((input) => input.default !== null)
                .map((input) => [
                    input.key,
                    input.default as string | number | boolean,
                ]),
        );

    // Install
    const open = ref(false);
    const form = useForm<{
        app: string | null;
        inputs: Record<string, string | number | boolean>;
    }>({ app: null, inputs: {} });

    const selected = computed(() =>
        props.options.find((option) => option.slug === form.app),
    );

    // The apps that fit, then those that do not, disabled with their reason.
    const appOptions = computed(() => [
        ...props.options.map((option) => ({
            value: option.slug,
            label: option.name,
        })),
        ...(props.unavailable ?? []).map((app) => ({
            value: app.slug,
            label: `${app.name}: ${app.reason}`,
            disabled: true,
        })),
    ]);

    const resetInputs = () => {
        form.inputs = defaults(selected.value?.inputs ?? []);
    };

    const openDialog = () => {
        form.clearErrors();
        form.app = props.options[0]?.slug ?? null;
        resetInputs();
        open.value = true;
    };

    const submit = () => {
        if (
            server !== props.server ||
            props.disabled ||
            busy.value ||
            form.processing ||
            !selected.value
        )
            return;
        form.submit(action(server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };
    const retryInstallation = (app: AppInstallation) =>
        !props.disabled &&
        !busy.value &&
        current(app)?.status === 'failed' &&
        router.visit(retry(app.uuid), { preserveScroll: true });

    // Actions
    const actionOpen = ref(false);
    const running = ref<{ app: AppInstallation; action: AppAction } | null>(
        null,
    );
    const actionForm = useForm<{
        inputs: Record<string, string | number | boolean>;
    }>({ inputs: {} });

    // Refusals of the action itself (not of one input), e.g. an unknown action.
    const actionError = computed(
        () => (actionForm.errors as Record<string, string | undefined>).action,
    );

    const openAction = (app: AppInstallation, action: AppAction) => {
        running.value = { app, action };
        actionForm.clearErrors();
        actionForm.inputs = defaults(action.inputs);
        actionOpen.value = true;
    };

    const submitAction = () => {
        const target = running.value && current(running.value.app);
        if (
            !running.value ||
            !target ||
            props.disabled ||
            actionForm.processing ||
            runBusy(target) ||
            !target.actions.some(
                (item) => item.key === running.value?.action.key,
            )
        ) {
            return;
        }

        actionForm.submit(
            actionRoute({
                appInstallation: running.value.app.uuid,
                action: running.value.action.key,
            }),
            {
                preserveScroll: true,
                onSuccess: () => (actionOpen.value = false),
            },
        );
    };

    // Uninstall
    const uninstallOpen = ref(false);
    const removing = ref<AppInstallation | null>(null);
    const uninstallForm = useForm({});

    const openUninstall = (app: AppInstallation) => {
        removing.value = app;
        uninstallOpen.value = true;
    };

    const submitUninstall = () => {
        if (
            !removing.value ||
            props.disabled ||
            busy.value ||
            uninstallForm.processing ||
            !current(removing.value)?.can_uninstall
        ) {
            return;
        }

        uninstallForm.submit(uninstall(removing.value.uuid), {
            preserveScroll: true,
            onSuccess: () => (uninstallOpen.value = false),
        });
    };

    // Upgrade
    const upgradeOpen = ref(false);
    const upgrading = ref<AppInstallation | null>(null);
    const upgradeForm = useForm<{
        inputs: Record<string, string | number | boolean>;
    }>({ inputs: {} });

    // Refusals of the upgrade itself, e.g. a version that no longer fits.
    const upgradeError = computed(
        () =>
            (upgradeForm.errors as Record<string, string | undefined>).upgrade,
    );

    const openUpgrade = (app: AppInstallation) => {
        upgrading.value = app;
        upgradeForm.clearErrors();
        upgradeForm.inputs = defaults(app.upgrade?.inputs ?? []);
        upgradeOpen.value = true;
    };

    const submitUpgrade = () => {
        if (
            !upgrading.value?.upgrade ||
            props.disabled ||
            busy.value ||
            upgradeForm.processing ||
            current(upgrading.value)?.upgrade?.version !==
                upgrading.value.upgrade.version
        ) {
            return;
        }

        upgradeForm.submit(upgradeRoute(upgrading.value.uuid), {
            preserveScroll: true,
            onSuccess: () => (upgradeOpen.value = false),
        });
    };

    // Cancel a running installer or run (docs/adr/0030)
    const cancelOpen = ref(false);
    const cancelling = ref<{ app: AppInstallation; run: AppRun | null } | null>(
        null,
    );
    const cancelForm = useForm({});

    const openCancel = (app: AppInstallation, run: AppRun | null = null) => {
        cancelling.value = { app, run };
        cancelOpen.value = true;
    };

    const submitCancel = () => {
        if (cancelling.value === null) {
            return;
        }

        const { app, run } = cancelling.value;

        const target = current(app);
        if (
            cancelForm.processing ||
            !target ||
            (run
                ? !target.runs.some(
                      (item) =>
                          item.uuid === run.uuid && item.status === 'running',
                  )
                : target.status !== 'installing')
        )
            return;
        cancelForm.submit(
            run === null ? cancelRoute(app.uuid) : cancelRunRoute(run.uuid),
            {
                preserveScroll: true,
                onSuccess: () => (cancelOpen.value = false),
            },
        );
    };

    // App and action inputs may contain passwords. Drop them on dismissal.
    watch(open, (visible) => {
        if (!visible) form.inputs = {};
    });
    watch(actionOpen, (visible) => {
        if (!visible) actionForm.inputs = {};
    });
    watch(upgradeOpen, (visible) => {
        if (!visible) upgradeForm.inputs = {};
    });

    const runLabel = (run: AppRun) => {
        if (run.kind === 'upgrade') {
            return trans('Upgrade to :version', {
                version: run.target_version ?? '',
            });
        }

        return run.kind === 'uninstall'
            ? trans('Uninstall')
            : text(run.action, '');
    };

    // Logs (docs/adr/0021)
    const logOpen = ref(false);
    const logHeading = ref('');
    const logOptions = ref<{ value: string; label: string }[]>([]);

    const openAppLog = (app: AppInstallation) => {
        logHeading.value = trans(':app log', { app: app.app });
        logOptions.value = app.logs.map((log) => ({
            value: log.uuid,
            label: trans('Attempt :attempt, :time', {
                attempt: String(log.attempt ?? 1),
                time: formatDateTime(log.created_at),
            }),
        }));
        logOpen.value = true;
    };

    const openRunLog = (app: AppInstallation, run: AppRun) => {
        if (run.log === null) {
            return;
        }

        logHeading.value = `${app.app}: ${runLabel(run)}`;
        logOptions.value = [{ value: run.log, label: runLabel(run) }];
        logOpen.value = true;
    };

    return {
        showOutputs,
        statusLabels,
        statusTone,
        runStatusLabels,
        runStatusTone,
        text,
        runBusy,
        busy,
        open,
        form,
        selected,
        appOptions,
        resetInputs,
        openDialog,
        submit,
        retryInstallation,
        actionOpen,
        running,
        actionForm,
        actionError,
        openAction,
        submitAction,
        uninstallOpen,
        removing,
        uninstallForm,
        openUninstall,
        submitUninstall,
        upgradeOpen,
        upgrading,
        upgradeForm,
        upgradeError,
        openUpgrade,
        submitUpgrade,
        cancelOpen,
        cancelling,
        cancelForm,
        openCancel,
        submitCancel,
        runLabel,
        logOpen,
        logHeading,
        logOptions,
        openAppLog,
        openRunLog,
        formatDateTime,
        formatPercent,
    };
}

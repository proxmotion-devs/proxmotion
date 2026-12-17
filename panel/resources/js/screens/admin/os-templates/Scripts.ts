import { draftConfirmation, useDraftRun } from './confirmation';
import { fields } from '../infrastructure';
import { destroy, discard, publish } from '@/routes/admin/os-templates/scripts';
import { router, setLayoutProps, useForm, usePoll } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, ref, watch } from 'vue';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import {
    store as storeCustom,
    update as updateCustom,
} from '@/routes/admin/os-templates/custom-scripts';
import { run, update } from '@/routes/admin/os-templates/scripts';
import { index, scripts as scriptsPage } from '@/routes/admin/os-templates';
import type {
    CustomScript,
    GuestScriptEvent,
    GuestScriptRun,
    GuestScriptSlot,
    KernelFamily,
    OsPlatform,
    ScriptServerOption,
} from '@/types/admin';

export type Props = {
    template: {
        uuid: string;
        name: string;
        platform: OsPlatform;
        kernel_family: KernelFamily;
    };
    scripts: GuestScriptSlot[];
    logs: Record<GuestScriptEvent, GuestScriptRun[]>;
    customScripts: CustomScript[];
    customLogs: Record<string, GuestScriptRun[]>;
    servers: ScriptServerOption[];
    maxBytes: number;
    canTrace: boolean;
};

// When the scripts run (CreateServerPipeline::BUILD_STAGES, docs/adr/0010).
// Nothing runs before the first boot: the template is cloned, not installed.
export type Stage = { title: string; detail: string; event?: GuestScriptEvent };

export function useScripts(props: Readonly<Props>) {
    const defaultScriptLabels: Record<KernelFamily, string> = {
        linux: 'Default Linux script',
        windows: 'Default Windows script',
        freebsd: 'Default FreeBSD script',
    };

    setLayoutProps({
        breadcrumbs: [
            { title: 'OS templates', href: index() },
            {
                title: props.template.name,
                href: scriptsPage(props.template.uuid),
            },
        ],
    });

    // English keys, translated in the template.
    const eventTitles: Record<GuestScriptEvent, string> = {
        provisioned: 'After installation',
        addresses_changed: 'Additional IP addresses',
        disk_resized: 'Disk grown',
        password_reset: 'Password reset',
        hostname_changed: 'Hostname changed',
        ssh_keys_changed: 'SSH keys changed',
    };
    const eventDescriptions: Record<GuestScriptEvent, string> = {
        provisioned:
            'Runs once after the server was created or reinstalled, after its additional addresses and before the checks from inside; the server becomes active only afterwards. The reason input says create, reinstall or trial. There is no default script.',
        addresses_changed:
            'Configures the additional IP addresses after creation, reinstall and every resource change; also removes released ones.',
        disk_resized:
            'Grows the partition and file system right after an upgrade enlarged the disk.',
        hostname_changed:
            'Renames the system when the hostname is changed. On Windows the new name takes effect at the next restart.',
        password_reset:
            'Replaces the guest agent setting the password. The new password arrives on standard input; if the script fails, the reset fails and no new password is shown.',
        ssh_keys_changed:
            'Writes the SSH keys added and deleted on the server page or through the billing system into the authorized keys of root (Administrator on Windows). Lines it does not know stay. If the script fails, the change fails and the server keeps its list of keys.',
    };

    const installStages: Stage[] = [
        {
            title: 'Clone and first boot',
            detail: 'No script: cloud-init (Cloudbase-Init on Windows) sets the user, password, SSH keys, network and hostname.',
        },
        {
            title: 'Guest agent',
            detail: 'Waits for the guest agent, then for cloud-init (Linux) or Windows setup to finish.',
        },
        {
            title: 'Additional IP addresses',
            detail: 'Only when the server has additional addresses.',
            event: 'addresses_changed',
        },
        {
            title: 'After installation',
            detail: 'Only when this template has a script.',
            event: 'provisioned',
        },
        {
            title: 'Checks from inside',
            detail: 'Addresses, gateways, DNS, hostname and disk; a failed check only warns.',
        },
        {
            title: 'Server active',
            detail: 'An app chosen with the order or the reinstall starts now.',
        },
    ];
    const laterStages: Stage[] = [
        {
            title: 'Additional IP addresses',
            detail: 'After address edits, resource changes and moves to another location.',
            event: 'addresses_changed',
        },
        {
            title: 'Disk grown',
            detail: 'After an upgrade enlarged the disk.',
            event: 'disk_resized',
        },
        {
            title: 'Hostname changed',
            detail: 'When the server is renamed.',
            event: 'hostname_changed',
        },
        {
            title: 'Password reset',
            detail: 'When the root or Administrator password is reset.',
            event: 'password_reset',
        },
        {
            title: 'SSH keys changed',
            detail: 'When SSH keys are added or deleted.',
            event: 'ssh_keys_changed',
        },
    ];

    const stageGroups = [
        {
            title: 'Create and reinstall',
            stages: installStages,
            numbered: true,
        },
        { title: 'Later changes', stages: laterStages, numbered: false },
    ];

    const timeLimit = (seconds: number) =>
        seconds % 60 === 0 && seconds > 60
            ? trans(':count minutes', { count: String(seconds / 60) })
            : trans(':count seconds', { count: String(seconds) });

    // The editor shows the draft when there is one, otherwise what runs now.
    const shown = (slot: GuestScriptSlot) =>
        slot.draft ?? slot.content ?? slot.default ?? '';

    const forms = Object.fromEntries(
        props.scripts.map((slot) => [
            slot.event,
            useForm({ script: shown(slot) }),
        ]),
    ) as Record<
        GuestScriptEvent,
        ReturnType<typeof useForm<{ script: string }>>
    >;
    useUnsavedChanges(() => Object.values(forms).some((form) => form.isDirty));

    const tryOn = reactive(
        Object.fromEntries(
            props.scripts.map((slot) => [
                slot.event,
                props.servers[0]?.value ?? null,
            ]),
        ) as Record<GuestScriptEvent, string | null>,
    );
    const trace = reactive(
        Object.fromEntries(
            props.scripts.map((slot) => [slot.event, false]),
        ) as Record<GuestScriptEvent, boolean>,
    );

    // After a reload the editor follows what was saved, published or discarded.
    const resync = (event: GuestScriptEvent) => {
        const slot = props.scripts.find((item) => item.event === event);

        if (slot) {
            forms[event].defaults({ script: shown(slot) });
            forms[event].reset();
        }
    };

    const save = (event: GuestScriptEvent) => {
        if (forms[event].processing) return;
        forms[event].submit(update([props.template.uuid, event]), {
            preserveScroll: true,
            onSuccess: () => resync(event),
        });
    };

    const visit = (
        operation: 'publish' | 'discard' | 'destroy',
        event: GuestScriptEvent,
    ) => {
        if (operation === 'publish' && forms[event].isDirty) return;
        router.visit(
            { publish, discard, destroy }[operation]([
                props.template.uuid,
                event,
            ]),
            {
                preserveScroll: true,
                onSuccess: () => resync(event),
            },
        );
    };

    // Trials are queued: follow the runs until a new one has shown up and
    // finished (or none started within a minute, e.g. no queue worker). The key
    // is an event, or a custom script's uuid.
    const awaiting = ref<{
        key: string;
        after: string | null;
        since: number;
    } | null>(null);
    const runsFor = (key: string): GuestScriptRun[] =>
        (key in props.logs
            ? props.logs[key as GuestScriptEvent]
            : props.customLogs[key]) ?? [];
    const running = computed(() =>
        [...Object.values(props.logs), ...Object.values(props.customLogs)].some(
            (runs) => runs.some((item) => item.status === 'running'),
        ),
    );
    const { start: startPolling, stop: stopPolling } = usePoll(
        2000,
        { only: ['logs', 'customLogs'] },
        { autoStart: false },
    );

    watch(
        () => awaiting.value !== null || running.value,
        (value) => (value ? startPolling() : stopPolling()),
        { immediate: true },
    );
    watch(
        () => [props.logs, props.customLogs],
        () => {
            const wait = awaiting.value;

            if (wait === null) {
                return;
            }

            const newest = runsFor(wait.key)[0];
            const arrived =
                newest !== undefined &&
                newest.uuid !== wait.after &&
                newest.status !== 'running';

            if (arrived || Date.now() - wait.since > 60000) {
                awaiting.value = null;
            }
        },
    );

    // A draft runs on a server that is not a test server only with its hostname typed again.
    const { draftRun, requestConfirmation, clear } = useDraftRun();
    const draftRunOpen = computed({
        get: () => draftRun.value !== null,
        set: (value: boolean) => {
            if (!value) {
                clear();
            }
        },
    });

    const tryScript = (slot: GuestScriptSlot) => {
        const after = props.logs[slot.event]?.[0]?.uuid ?? null;
        const action = run([props.template.uuid, slot.event]);
        const data = {
            server: tryOn[slot.event],
            draft: slot.draft !== null,
            trace: props.canTrace && trace[slot.event],
        };
        const server = props.servers.find((item) => item.value === data.server);

        if (!slot.can_be_tried || !server || forms[slot.event].isDirty) return;
        if (data.draft && !server.test) {
            const hostname = server.hostname;
            const draft = slot.draft;
            const templateId = props.template.uuid;
            requestConfirmation(
                draftConfirmation(server.hostname, action, data, () =>
                    follow(slot.event, after),
                ),
                () =>
                    props.template.uuid === templateId &&
                    props.scripts.some(
                        (s) =>
                            s.event === slot.event &&
                            s.can_be_tried &&
                            s.draft === draft,
                    ) &&
                    !forms[slot.event].isDirty &&
                    tryOn[slot.event] === data.server &&
                    props.servers.some(
                        (s) =>
                            s.value === data.server &&
                            s.hostname === hostname &&
                            !s.test,
                    ),
            );

            return;
        }

        router.visit(action, {
            data,
            preserveScroll: true,
            onSuccess: () => follow(slot.event, after),
        });
    };

    // Questions before a script changes what runs on every server of the template.
    const asking = ref<{
        title: string;
        description: string;
        confirmLabel: string;
        destructive: boolean;
        go: () => void;
    } | null>(null);
    const askingOpen = computed({
        get: () => asking.value !== null,
        set: (value: boolean) => {
            if (!value) {
                asking.value = null;
            }
        },
    });
    const askPublish = (go: () => void) =>
        (asking.value = {
            title: 'Publish the draft?',
            description: trans(
                'From now on it runs instead of the script that runs now, on every server of this template.',
            ),
            confirmLabel: 'Publish',
            destructive: false,
            go,
        });
    const askDiscard = (go: () => void) =>
        (asking.value = {
            title: 'Discard the draft?',
            description: trans(
                'The draft is deleted. Servers keep running the script that runs now.',
            ),
            confirmLabel: 'Discard draft',
            destructive: true,
            go,
        });

    const follow = (key: string, after: string | null) => {
        const newest = runsFor(key)[0];

        // With a synchronous queue the run has finished already.
        if (
            newest === undefined ||
            newest.uuid === after ||
            newest.status === 'running'
        ) {
            awaiting.value = { key, after, since: Date.now() };
        }
    };

    const bytes = (text: string) => new TextEncoder().encode(text).length;

    // The published custom scripts that run after an event's own script, in order.
    const customAt = (event: GuestScriptEvent) =>
        props.customScripts
            .filter(
                (script) =>
                    script.content !== null && script.events.includes(event),
            )
            .map((script) => script.name);

    // Adding a custom script, or changing its name and triggers (docs/adr/0043).
    const events = Object.keys(eventTitles) as GuestScriptEvent[];
    const settingsOpen = ref(false);
    const editing = ref<CustomScript | null>(null);
    const settings = useForm({
        name: '',
        manual: true,
        events: [] as GuestScriptEvent[],
        script: '',
    });

    const openSettings = (script: CustomScript | null) => {
        editing.value = script;
        settings.clearErrors();
        settings.defaults({
            name: script?.name ?? '',
            manual: script?.manual ?? true,
            events: script ? [...script.events] : [],
            script:
                props.template.platform === 'windows'
                    ? '$ErrorActionPreference = "Stop"\n'
                    : '#!/bin/sh\nset -eu\n',
        });
        settings.reset();
        settingsOpen.value = true;
    };

    const toggleEvent = (event: GuestScriptEvent, on: boolean) => {
        settings.events = on
            ? events.filter(
                  (item) => item === event || settings.events.includes(item),
              )
            : settings.events.filter((item) => item !== event);
    };

    const saveSettings = () => {
        if (settings.processing) return;
        const script = editing.value;

        settings
            .transform((data) =>
                script
                    ? {
                          name: data.name,
                          manual: data.manual,
                          events: data.events,
                      }
                    : data,
            )
            .submit(
                script
                    ? updateCustom([props.template.uuid, script.uuid])
                    : storeCustom(props.template.uuid),
                {
                    preserveScroll: true,
                    onSuccess: () => (settingsOpen.value = false),
                },
            );
    };
    return {
        defaultScriptLabels,
        eventTitles,
        eventDescriptions,
        stageGroups,
        timeLimit,
        forms: Object.fromEntries(
            props.scripts.map(({ event }) => [
                event,
                fields(forms[event], ['script', 'isDirty']),
            ]),
        ) as Record<
            GuestScriptEvent,
            Pick<
                (typeof forms)[GuestScriptEvent],
                'script' | 'isDirty' | 'processing' | 'errors'
            >
        >,
        tryOn,
        trace,
        save,
        visit,
        draftRun,
        draftRunOpen,
        tryScript,
        asking,
        askingOpen,
        askPublish,
        askDiscard,
        follow,
        bytes,
        customAt,
        events,
        settingsOpen,
        editing,
        settings: fields(settings, ['name', 'manual', 'events', 'script']),
        openSettings,
        toggleEvent,
        saveSettings,
    };
}

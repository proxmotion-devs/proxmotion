import { router, setLayoutProps, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useLiveReload } from '@/composables/useLiveReload';
import { usePendingVisit } from '@/lib/pendingVisit';
import {
    destroy,
    index,
    repair,
    rollback,
    show,
    state,
    unlock,
} from '@/routes/admin/extensions';
import { destroy as destroyHistory } from '@/routes/admin/extensions/history';
import type { Paginated } from '@/types/admin';
import type {
    DeviceCertificate,
    DeviceFormOptions,
    ExtensionDevice,
} from './devices';
import {
    extensionCategories,
    extensionStates,
    type InstalledExtension,
    type Message,
} from './Index';

export type Props = {
    extension: InstalledExtension & {
        /** The version the last update replaced, and why it cannot run here. */
        previous: {
            version: string;
            problems: Message[];
            /** Its connection is not encrypted: the sign-ins are deleted. */
            unencrypted: boolean;
        } | null;
    };
    devices: Paginated<ExtensionDevice>;
    /** Null without the permission, or while the extension cannot be read. */
    form: DeviceFormOptions | null;
    certificate: DeviceCertificate | null;
    manage: boolean;
    /** The password was confirmed lately, as every change needs. */
    confirmed: boolean;
};

/** One extension with its devices (docs/adr/0109 §9). */
export function useExtension(props: Readonly<Props>) {
    setLayoutProps({
        breadcrumbs: [
            { title: 'Extensions', href: index() },
            {
                title: props.extension.name,
                href: show(props.extension.key),
            },
        ],
    });

    const { pending, busy, visit } = usePendingVisit();
    const adding = ref(false);
    const uninstalling = ref(false);
    const goingBack = ref(false);
    const deleting = ref(false);
    const typed = ref('');
    const refusal = ref<string | null>(null);
    const key = computed(() => props.extension.key);

    useLiveReload(
        () => (props.devices.data.some((device) => device.reading) ? 10 : 60),
        () => ['devices'],
    );

    /** A redirect to the password page would lose what is typed: ask first. */
    function whenConfirmed(action: () => void) {
        if (props.confirmed) action();
        else router.visit(unlock({ query: { extension: key.value } }));
    }
    const send = (
        name: string,
        action: Parameters<typeof visit>[1],
        options: Parameters<typeof visit>[2] = {},
    ) => {
        refusal.value = null;
        visit(name, action, {
            ...options,
            onError: (errors) => {
                refusal.value = errors.package ?? null;
            },
        });
    };

    /** The pages of a module the menu links to (docs/adr/0115). */
    const inertia = usePage();
    const modulePages = computed(
        () =>
            inertia.props.modules?.find((module) => module.key === key.value)
                ?.pages ?? [],
    );
    /** A module without devices has nothing to list. */
    const hasDevices = computed(
        () =>
            props.devices.data.length > 0 ||
            !props.extension.details ||
            props.extension.details.connection !== null,
    );
    const canDelete = computed(() => typed.value.trim() === key.value);

    return {
        categories: extensionCategories,
        states: extensionStates,
        pending,
        busy,
        refusal,
        adding,
        uninstalling,
        goingBack,
        deleting,
        typed,
        canDelete,
        modulePages,
        hasDevices,
        add: () => whenConfirmed(() => (adding.value = true)),
        setEnabled: (enabled: boolean) =>
            whenConfirmed(() =>
                send('state', state(key.value), { data: { enabled } }),
            ),
        writeAgain: () =>
            whenConfirmed(() => send('repair', repair(key.value))),
        askRollback: () => whenConfirmed(() => (goingBack.value = true)),
        goBack: () => {
            goingBack.value = false;
            const version = props.extension.previous?.version;
            if (version !== undefined)
                send('rollback', rollback(key.value), { data: { version } });
        },
        askUninstall: () => whenConfirmed(() => (uninstalling.value = true)),
        uninstall: () => {
            uninstalling.value = false;
            send('uninstall', destroy(key.value));
        },
        askDelete: () =>
            whenConfirmed(() => {
                typed.value = '';
                deleting.value = true;
            }),
        deleteHistory: () => {
            if (!canDelete.value) return;
            send('history', destroyHistory(key.value), {
                data: { confirm: key.value },
                onFinish: () => (deleting.value = false),
            });
        },
    };
}

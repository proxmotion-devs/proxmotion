import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import {
    catalog as refreshCatalog,
    inspect,
    publisher as changePublisher,
    scope as changeScope,
    store,
    unlock,
} from '@/routes/admin/extensions';
import { usePendingVisit } from '@/lib/pendingVisit';
import type { StatusTone } from '@/types/admin';

export type ExtensionCategory =
    | 'hardware'
    | 'storage'
    | 'power'
    | 'network'
    | 'other';

export type ExtensionDetails = {
    key: string;
    name: string;
    version: string;
    publisher: string;
    /** SHA-256 of the key the package is signed with; null for one only the catalog vouches for. */
    fingerprint: string | null;
    category: ExtensionCategory;
    description: string;
    notes: string | null;
    homepage: string | null;
    panel: string | null;
    dependencies: Record<string, string>;
    /** The only requests it may send to a device. */
    requests: string[];
    /** What a module may read from the panel, as English keys (docs/adr/0115). */
    permissions?: string[];
    /** Null for a package without devices. */
    connection: string | null;
    languages: string[];
    size: number;
};

/** An English key with its values. */
export type Message = { key: string; params: Record<string, string> };

/** Why its publisher is believed, or not (docs/adr/0109 §10). */
export type ExtensionTrust =
    | 'approved'
    | 'trusted'
    | 'verified'
    | 'unknown'
    | 'withdrawn'
    | 'revoked';

export type ExtensionState =
    | 'ready'
    | 'disabled'
    | 'uninstalled'
    | 'untrusted'
    | 'damaged'
    | 'incompatible';

export type InstalledExtension = {
    automation?: {
        roles?: number[] | null;
        onConfigure?: string | null;
        billing?: boolean;
        reports?: string[];
        feeds: string[];
        schedule: string | null;
        enabled: boolean;
        allowed: string[];
        digest: string;
    };
    key: string;
    name: string;
    version: string | null;
    installed_at: string | null;
    installed_by: string | null;
    enabled: boolean;
    devices: number;
    /** Devices whose last reading gave nothing. */
    failing: number;
    /** Uninstalled ones are listed while their devices and history are kept. */
    state: ExtensionState;
    problem: Message | null;
    details: ExtensionDetails | null;
    /** The newer version the catalog has. */
    update: string | null;
    trust: ExtensionTrust | null;
};

export type ExtensionInspection = {
    digest: string;
    details: ExtensionDetails;
    /** An update: the version it replaces and what is new in it to accept. */
    changes: {
        from: string;
        requests: string[];
        /** New panel permissions of a module, as English keys. */
        permissions?: string[];
        connection: { from: string; to: string } | null;
        /** It leaves TLS: the saved sign-ins are deleted. */
        unencrypted: boolean;
    } | null;
    /** An update that may do more: the administrator has to agree to it. */
    expands: boolean;
    /** What stops the installation. */
    objections: Message[];
    trust: ExtensionTrust;
    /** False: only an Owner may accept this publisher. */
    allowed: boolean;
};

/** An extension the catalog offers. */
export type ExtensionOffer = {
    key: string;
    name: string;
    publisher: string;
    category: ExtensionCategory;
    description: string;
    homepage: string | null;
    /** The newest one this panel can run. */
    version: string | null;
    installed: string | null;
};

export type ExtensionPublisher = {
    id: number;
    name: string;
    fingerprint: string;
    /** Proxmotion checked whose key it is. */
    verified: boolean;
    trust: ExtensionTrust;
    trusted_at: string | null;
    trusted_by: string | null;
    /** Names of the installed extensions it signed. */
    extensions: string[];
};

export type Props = {
    extensions: InstalledExtension[];
    catalog: {
        enabled: boolean;
        checked_at: string | null;
        failed: boolean;
        extensions: ExtensionOffer[];
    };
    publishers: ExtensionPublisher[];
    inspection: ExtensionInspection | null;
    manage: boolean;
    /** Only Owners decide which publishers are trusted. */
    owner: boolean;
    moduleAccess?: {
        roles?: { id: number; name: string }[];
        nodes: { id: number; name: string }[];
        selected: Record<string, number[]>;
    } | null;
    /** The password was confirmed lately, as every change needs. */
    confirmed: boolean;
};

export const extensionCategories: Record<ExtensionCategory, string> = {
    hardware: 'Hardware',
    storage: 'Storage',
    power: 'Power',
    network: 'Network',
    other: 'Other',
};
export const extensionStates: Record<
    ExtensionState,
    { label: string; tone: StatusTone }
> = {
    ready: { label: 'Installed', tone: 'success' },
    disabled: { label: 'Disabled', tone: 'neutral' },
    uninstalled: { label: 'Uninstalled', tone: 'neutral' },
    untrusted: { label: 'Stopped', tone: 'danger' },
    damaged: { label: 'Damaged', tone: 'danger' },
    incompatible: { label: 'Not compatible', tone: 'warning' },
};

export const extensionTrust: Record<
    ExtensionTrust,
    { label: string; tone: StatusTone }
> = {
    approved: { label: 'Approved by Proxmotion', tone: 'success' },
    trusted: { label: 'Trusted by an Owner', tone: 'success' },
    verified: { label: 'Verified publisher', tone: 'neutral' },
    unknown: { label: 'Unknown publisher', tone: 'warning' },
    withdrawn: { label: 'Not trusted', tone: 'danger' },
    revoked: { label: 'Revoked', tone: 'danger' },
};

export function useExtensions(props: Props) {
    const page = usePage();
    const search = ref('');
    const category = ref<ExtensionCategory | ''>('');
    /** The package the shown inspection belongs to was chosen on this page. */
    const reviewed = ref(false);
    const withdrawing = ref<ExtensionPublisher>();
    const { pending, busy, visit } = usePendingVisit();
    const form = useForm({
        package: null as File | null,
        listed: null as string | null,
        digest: '',
        from: null as string | null,
        trusted: false,
        expansion: false,
    });

    const rows = computed(() => {
        const term = search.value.trim().toLocaleLowerCase();

        return props.extensions.filter(
            ({ key, name, details }) =>
                (category.value === '' ||
                    details?.category === category.value) &&
                [key, name, details?.publisher, details?.description].some(
                    (text) => text?.toLocaleLowerCase().includes(term),
                ),
        );
    });
    /** The package chosen last, once the server has looked at it. */
    const review = computed(() => (reviewed.value ? props.inspection : null));
    /** Why the last package was refused. */
    const refusal = computed(() => page.props.errors?.package ?? null);
    const installable = computed(
        () =>
            review.value !== null &&
            review.value.allowed &&
            review.value.objections.length === 0 &&
            (!review.value.expands || form.expansion) &&
            !form.processing,
    );

    /** Changes need a password confirmed lately; asked before a file is chosen. */
    function confirmPassword() {
        router.visit(unlock());
    }

    function clear() {
        reviewed.value = false;
        // Not only reset(): Inertia keeps what was sent last as the defaults.
        form.reset();
        form.package = null;
        form.listed = null;
        form.trusted = false;
        form.expansion = false;
        form.clearErrors();
    }

    function choose(event: Event) {
        const input = event.target as HTMLInputElement;
        const file = input.files?.[0];
        // The same file may be chosen again after it was changed.
        input.value = '';
        if (!file || form.processing) return;
        clear();
        form.package = file;
        look();
    }

    /** Looks at a version of the catalog: the panel downloads it. */
    function offer(key: string, version: string) {
        if (form.processing) return;
        if (!props.confirmed) return confirmPassword();
        clear();
        form.listed = `${key}@${version}`;
        look();
    }

    function look() {
        form.transform((data) =>
            data.listed ? { listed: data.listed } : { package: data.package },
        ).submit(inspect(), {
            preserveScroll: true,
            onSuccess: () => {
                reviewed.value = true;
            },
        });
    }

    function install() {
        if (!installable.value || !review.value) return;
        form.digest = review.value.digest;
        form.from = review.value.changes?.from ?? null;
        // The button said so; otherwise nobody agreed to trust the publisher.
        form.trusted = ['verified', 'unknown'].includes(review.value.trust);
        form.transform(({ package: file, listed, ...data }) => ({
            ...data,
            ...(listed ? { listed } : { package: file }),
        })).submit(store(), { preserveScroll: true, onSuccess: clear });
    }

    function setTrust(publisher: ExtensionPublisher, trusted: boolean) {
        if (!props.confirmed) return confirmPassword();
        withdrawing.value = undefined;
        visit(`publisher-${publisher.id}`, changePublisher(publisher.id), {
            data: { trusted },
        });
    }

    return {
        search,
        category,
        categories: extensionCategories,
        states: extensionStates,
        rows,
        form,
        review,
        refusal,
        installable,
        confirmPassword,
        choose,
        offer,
        install,
        clear,
        trust: extensionTrust,
        pending,
        busy,
        refresh: () => visit('catalog', refreshCatalog()),
        withdrawing,
        selectRole: (event: Event) => {
            const role = event.currentTarget as HTMLInputElement;
            const restriction = role.form?.querySelector<HTMLInputElement>(
                'input[name="restrict"]',
            );
            if (restriction && role.checked) restriction.checked = true;
        },
        saveScope: (key: string, event: Event) => {
            if (!props.confirmed) return confirmPassword();
            const data = new FormData(event.currentTarget as HTMLFormElement);
            const setup = (
                event.currentTarget as HTMLFormElement
            ).querySelector<HTMLInputElement>('input[name="configure"]');
            if (setup) setup.checked = false;
            const digest = data.get('digest');
            visit('scope-' + key, changeScope(key), {
                data: {
                    nodes: data.getAll('nodes').map(Number),
                    digest: typeof digest === 'string' ? digest : '',
                    feeds: data.getAll('feeds').map(String),
                    roles: data.has('restrict')
                        ? data.getAll('roles').map(Number)
                        : null,
                    configure: data.has('configure'),
                    billing: data.has('billing'),
                    schedule: data.has('schedule'),
                },
            });
        },
        askWithdraw: (publisher: ExtensionPublisher) => {
            if (props.confirmed) withdrawing.value = publisher;
            else confirmPassword();
        },
        setTrust,
    };
}

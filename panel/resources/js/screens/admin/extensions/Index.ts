import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import {
    destroy,
    inspect,
    repair,
    store,
    unlock,
} from '@/routes/admin/extensions';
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
    /** SHA-256 of the key the package is signed with. */
    fingerprint: string;
    category: ExtensionCategory;
    description: string;
    notes: string | null;
    homepage: string | null;
    panel: string | null;
    dependencies: Record<string, string>;
    /** The only requests it may send to a device. */
    requests: string[];
    connection: string;
    languages: string[];
    size: number;
};

export type ExtensionState = 'ready' | 'damaged' | 'incompatible';

export type InstalledExtension = {
    key: string;
    name: string;
    version: string | null;
    installed_at: string | null;
    installed_by: string | null;
    state: ExtensionState;
    /** An English key. */
    problem: string | null;
    details: ExtensionDetails | null;
};

export type ExtensionInspection = {
    digest: string;
    details: ExtensionDetails;
    /** What stops the installation: English keys with their values. */
    objections: { key: string; params: Record<string, string> }[];
    new_publisher: boolean;
    /** False: only an Owner may accept this publisher. */
    allowed: boolean;
};

export type Props = {
    extensions: InstalledExtension[];
    inspection: ExtensionInspection | null;
    manage: boolean;
    /** The password was confirmed lately, as every change needs. */
    confirmed: boolean;
};

const categories: Record<ExtensionCategory, string> = {
    hardware: 'Hardware',
    storage: 'Storage',
    power: 'Power',
    network: 'Network',
    other: 'Other',
};
const states: Record<ExtensionState, { label: string; tone: StatusTone }> = {
    ready: { label: 'Installed', tone: 'success' },
    damaged: { label: 'Damaged', tone: 'danger' },
    incompatible: { label: 'Not compatible', tone: 'warning' },
};

export function useExtensions(props: Props) {
    const page = usePage();
    const search = ref('');
    const category = ref<ExtensionCategory | ''>('');
    const removing = ref<InstalledExtension>();
    const reviewed = ref<File>();
    const { pending, busy, visit } = usePendingVisit();
    const form = useForm({
        package: null as File | null,
        digest: '',
        trusted: false,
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
    /** Why the last action was refused: installing, repairing or uninstalling. */
    const refusal = computed(() => page.props.errors?.package ?? null);
    const installable = computed(
        () =>
            review.value !== null &&
            review.value.allowed &&
            review.value.objections.length === 0 &&
            !form.processing,
    );

    /** Changes need a password confirmed lately; asked before a file is chosen. */
    function confirmPassword() {
        router.visit(unlock());
    }

    function clear() {
        reviewed.value = undefined;
        form.reset();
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
        form.submit(inspect(), {
            preserveScroll: true,
            onSuccess: () => {
                reviewed.value = file;
            },
        });
    }

    function install() {
        if (!installable.value || !review.value) return;
        form.digest = review.value.digest;
        form.trusted = true;
        form.submit(store(), { preserveScroll: true, onSuccess: clear });
    }

    function writeAgain(extension: InstalledExtension) {
        visit(extension.key, repair(extension.key));
    }

    function uninstall() {
        const extension = removing.value;
        removing.value = undefined;
        if (extension) visit(extension.key, destroy(extension.key));
    }

    return {
        search,
        category,
        categories,
        states,
        rows,
        form,
        review,
        refusal,
        installable,
        removing,
        pending,
        busy,
        confirmPassword,
        choose,
        install,
        clear,
        writeAgain,
        uninstall,
    };
}

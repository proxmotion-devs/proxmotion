import { fields } from '../infrastructure';
import { remove } from '@/routes/admin/apps/packages';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import type { AppOsVersion } from '@/lib/appFilters';
import {
    matchesFilters,
    osFilterOptions,
    type OsFilter,
    type PlatformFilter,
} from '@/lib/appFilters';
import {
    edit,
    importMethod as importRoute,
    store,
    update,
} from '@/routes/admin/apps';
import { store as storePackage } from '@/routes/admin/apps/packages';
import type { AppText } from '@/types/admin';

export type Props = {
    osVersions: AppOsVersion[];
    apps: {
        slug: string;
        name: string;
        source: 'bundled' | 'custom';
        /** A bundled app an administrator edited in place. */
        modified: boolean;
        published: boolean;
        draft_version: string | null;
        /** Never published and its draft has schema errors: open it in the editor. */
        draft_invalid: boolean;
        version: string | null;
        category: string;
        description: AppText;
        platform: string;
        recipe_os: string[];
        suggested_ids: number[];
        os_version_ids: number[];
        billing: 'free' | 'paid';
        is_active: boolean;
        installed_count: number;
        /** Installations use it: it can be deactivated, not removed. */
        in_use: boolean;
    }[];
};

export function useIndex(props: Readonly<Props>) {
    const page = usePage<{ locale: string }>();

    const describe = (text: AppText) =>
        (page.props.locale === 'tr' ? text.tr : null) ?? text.en;

    // The operating system versions an app is offered on (docs/adr/0026).
    // The app whose systems are open, by slug: the props refresh after each tick.
    const systemsSlug = ref<string | null>(null);
    const systemsFor = computed(
        () => props.apps.find((app) => app.slug === systemsSlug.value) ?? null,
    );
    const systemsOpen = computed({
        get: () => systemsFor.value !== null,
        set: (value: boolean) => {
            if (!value) {
                systemsSlug.value = null;
            }
        },
    });

    /** "Ubuntu 22.04, 24.04 · Debian 12". */
    const tickedLabel = (ids: number[]) => {
        const bySystem = new Map<string, string[]>();

        for (const version of props.osVersions) {
            if (ids.includes(version.id)) {
                bySystem.set(version.system, [
                    ...(bySystem.get(version.system) ?? []),
                    version.version,
                ]);
            }
        }

        return [...bySystem.entries()]
            .map(([system, versions]) => `${system} ${versions.join(', ')}`)
            .join(' · ');
    };

    // Filters by platform and by the systems an app is ticked for.
    const platformFilter = ref<PlatformFilter>('all');
    const osFilter = ref<OsFilter>('all');

    const platformFilterOptions = computed(() => [
        { value: 'all' as const, label: trans('All platforms') },
        { value: 'linux' as const, label: trans('Linux') },
        { value: 'windows' as const, label: trans('Windows') },
    ]);

    const osOptions = computed(() => [
        { value: 'all', label: trans('All operating systems') },
        { value: 'none', label: trans('Not offered on any system') },
        ...osFilterOptions(
            props.osVersions,
            platformFilter.value,
            trans('All versions'),
        ),
    ]);

    // A system of the other platform is no longer listed.
    watch(platformFilter, () => {
        if (
            !osOptions.value.some((option) => option.value === osFilter.value)
        ) {
            osFilter.value = 'all';
        }
    });

    const filteredApps = computed(() =>
        props.apps.filter((app) =>
            matchesFilters(
                app,
                platformFilter.value,
                osFilter.value,
                props.osVersions,
            ),
        ),
    );

    const filtered = computed(
        () => platformFilter.value !== 'all' || osFilter.value !== 'all',
    );

    const clearFilters = () => {
        platformFilter.value = 'all';
        osFilter.value = 'all';
    };

    const toggle = (slug: string, active: boolean) =>
        router.visit(update(slug), {
            data: { is_active: active },
            preserveScroll: true,
        });

    const createOpen = ref(false);
    const createForm = useForm({ slug: '', name: '', platform: 'linux' });
    // Windows apps run PowerShell scripts (docs/adr/0029).
    const platformOptions = [
        { value: 'linux', label: 'Linux' },
        { value: 'windows', label: 'Windows' },
    ];

    // Import a recipe zip as a new custom app (docs/adr/0018 §5); the panel opens its editor.
    const importOpen = ref(false);
    const importForm = useForm<{
        archive: File | null;
        slug: string;
        name: string;
    }>({ archive: null, slug: '', name: '' });

    const openImport = () => {
        importForm.reset();
        importForm.clearErrors();
        importOpen.value = true;
    };

    const pickArchive = (event: Event) => {
        importForm.archive =
            (event.target as HTMLInputElement).files?.item(0) ?? null;
    };

    const submitImport = () =>
        !importForm.processing &&
        importForm.submit(importRoute(), {
            onSuccess: () => (importOpen.value = false),
        });

    // Install an app from a .proxapp package (docs/adr/0042); the next page shows what it changes.
    const packageOpen = ref(false);
    const packageForm = useForm<{ package: File | null }>({ package: null });

    const openPackage = () => {
        packageForm.reset();
        packageForm.clearErrors();
        packageOpen.value = true;
    };

    const pickPackage = (event: Event) => {
        packageForm.package =
            (event.target as HTMLInputElement).files?.item(0) ?? null;
    };

    const submitPackage = () =>
        !packageForm.processing &&
        packageForm.submit(storePackage(), {
            onSuccess: () => (packageOpen.value = false),
        });

    const submitCreate = () =>
        !createForm.processing &&
        createForm.submit(store(), {
            onSuccess: () => {
                const slug = createForm.slug;
                createOpen.value = false;
                router.visit(edit(slug));
            },
        });
    return {
        describe,
        systemsSlug,
        systemsFor,
        systemsOpen,
        tickedLabel,
        platformFilter,
        osFilter,
        platformFilterOptions,
        osOptions,
        filteredApps,
        filtered,
        clearFilters,
        toggle,
        createOpen,
        openCreate: () => {
            createForm.reset();
            createForm.clearErrors();
            createOpen.value = true;
        },
        removePackage: (slug: string, finish: () => void) => {
            if (
                !props.apps.some(
                    (a) =>
                        a.slug === slug && a.source === 'bundled' && !a.in_use,
                )
            )
                return finish();
            router.visit(remove(slug), {
                preserveScroll: true,
                onFinish: finish,
            });
        },
        createForm: fields(createForm, ['slug', 'name', 'platform']),
        platformOptions,
        importOpen,
        importForm: fields(importForm, ['slug', 'name']),
        openImport,
        pickArchive,
        submitImport,
        packageOpen,
        packageForm: fields(packageForm, []),
        openPackage,
        pickPackage,
        submitPackage,
        submitCreate,
    };
}

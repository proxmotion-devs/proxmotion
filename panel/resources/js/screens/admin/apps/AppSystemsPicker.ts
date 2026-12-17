import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { systems as saveSystems } from '@/routes/admin/apps';
import type { AppOsVersion } from '@/lib/appFilters';

export type AppSystemsPickerProps = {
    app: {
        slug: string;
        platform: string;
        suggested_ids: number[];
        os_version_ids: number[];
    };
    osVersions: AppOsVersion[];
};
export function useAppSystems(props: Readonly<AppSystemsPickerProps>) {
    const ticked = ref<number[]>([...props.app.os_version_ids]);
    const saving = ref(false);
    const error = ref<string | null>(null);

    watch(
        () => props.app.os_version_ids,
        (ids) => (ticked.value = [...ids]),
    );

    /** The versions grouped by system. */
    const groups = computed(() => {
        const list: { system: string; versions: AppOsVersion[] }[] = [];

        for (const version of props.osVersions) {
            const group = list.find((entry) => entry.system === version.system);

            if (group) {
                group.versions.push(version);
            } else {
                list.push({ system: version.system, versions: [version] });
            }
        }

        return list;
    });

    /** A Linux app is never offered on Windows, and the other way round. */
    const fits = (version: AppOsVersion) =>
        version.platform === props.app.platform;

    const untickedSuggestions = computed(() =>
        props.app.suggested_ids.filter((id) => !ticked.value.includes(id)),
    );

    const save = (ids: number[]) => {
        if (saving.value) return;
        const before = ticked.value;
        ticked.value = ids;
        saving.value = true;
        error.value = null;

        router.put(
            saveSystems(props.app.slug).url,
            { os_version_ids: ids },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (errors) => {
                    ticked.value = before;
                    error.value = errors.os_version_ids ?? null;
                },
                onFinish: () => (saving.value = false),
            },
        );
    };

    const tick = (id: number, value: boolean | 'indeterminate') => {
        const others = ticked.value.filter((entry) => entry !== id);
        save(value === true ? [...others, id] : others);
    };

    const tickSuggested = () =>
        save([...new Set([...ticked.value, ...props.app.suggested_ids])]);

    return {
        ticked,
        saving,
        error,
        groups,
        fits,
        untickedSuggestions,
        tick,
        tickSuggested,
    };
}

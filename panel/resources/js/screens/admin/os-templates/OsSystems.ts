import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { kernelFamilyLabels, versionLabel } from '@/lib/osTemplates';
import type { OperatingSystem, SystemVersion } from '@/lib/osTemplates';
import { destroy, store, update } from '@/routes/admin/operating-systems';
import {
    destroy as destroyVersion,
    store as storeVersion,
} from '@/routes/admin/operating-systems/versions';
import { osIconFields, submitWithIcon } from '@/lib/osIcons';
import type { OsIcon } from '@/lib/osIcons';
import type { KernelFamily } from '@/types/admin';
import { fields } from '../infrastructure';

export function useOperatingSystems() {
    const familyOptions = (
        Object.keys(kernelFamilyLabels) as KernelFamily[]
    ).map((value) => ({ value, label: kernelFamilyLabels[value] }));

    // --- A system ---------------------------------------------------------

    const systemOpen = ref(false);
    const editing = ref<OperatingSystem | null>(null);

    const system = useForm({
        name: '',
        kernel_family: null as KernelFamily | null,
        ...osIconFields(),
    });

    /** What the system shows without an icon of its own. */
    const inheritedIcon = computed<OsIcon | null>(() =>
        editing.value
            ? {
                  url: editing.value.icon.fallback,
                  fallback: editing.value.icon.fallback,
              }
            : null,
    );

    const openSystem = (entry: OperatingSystem | null) => {
        editing.value = entry;
        system.clearErrors();
        system.defaults({
            name: entry?.name ?? '',
            kernel_family: entry?.kernel_family ?? null,
            ...osIconFields(entry),
        });
        system.reset();
        systemOpen.value = true;
    };

    const saveSystem = () => {
        if (system.processing || !system.kernel_family) {
            return;
        }

        submitWithIcon(
            system,
            editing.value ? update(editing.value.id) : store(),
            {
                preserveScroll: true,
                onSuccess: () => (systemOpen.value = false),
            },
        );
    };

    // --- A version --------------------------------------------------------

    const versionOpen = ref(false);
    const adding = ref<OperatingSystem | null>(null);

    const version = useForm({ version: '' });

    const openVersion = (entry: OperatingSystem) => {
        adding.value = entry;
        version.clearErrors();
        version.reset();
        versionOpen.value = true;
    };

    const saveVersion = () => {
        if (!version.processing && adding.value) {
            version.submit(storeVersion(adding.value.id), {
                preserveScroll: true,
                onSuccess: () => (versionOpen.value = false),
            });
        }
    };

    // Deleting a version also takes it off every app ticked for it, and adding
    // it back does not tick them again, so it is asked first (with the count).
    const removing = ref<{
        system: OperatingSystem;
        version: SystemVersion;
    } | null>(null);
    const removingOpen = ref(false);

    const askRemoveVersion = (entry: OperatingSystem, item: SystemVersion) => {
        removing.value = { system: entry, version: item };
        removingOpen.value = true;
    };

    const removeDescription = computed(() => {
        if (!removing.value) {
            return '';
        }

        const { system: entry, version: item } = removing.value;
        const name = versionLabel(entry, item.version);

        if (item.apps === 0) {
            return trans(':name is deleted. No OS template or app uses it.', {
                name,
            });
        }

        return item.apps === 1
            ? trans(
                  ':name is deleted and 1 app is no longer offered on it. Adding it back does not tick it again.',
                  { name },
              )
            : trans(
                  ':name is deleted and :count apps are no longer offered on it. Adding it back does not tick them again.',
                  { name, count: String(item.apps) },
              );
    });

    const removeVersion = () => {
        if (removing.value) {
            router.visit(
                destroyVersion({
                    operatingSystem: removing.value.system.id,
                    version: removing.value.version.id,
                }),
                { preserveScroll: true },
            );
        }
    };

    /** What deleting a whole system takes off the apps. */
    const systemDeleteDescription = (entry: OperatingSystem) =>
        entry.apps === 0
            ? undefined
            : entry.apps === 1
              ? 'Its versions are deleted too, and 1 app is no longer offered on them.'
              : 'Its versions are deleted too, and :count apps are no longer offered on them.';

    const inUse = (entry: OperatingSystem) =>
        entry.versions.some((item) => item.templates > 0);

    const remove = (id: number, finish: () => void) =>
        router.visit(destroy(id), { preserveScroll: true, onFinish: finish });
    return {
        familyOptions,
        systemOpen,
        editing,
        system: fields(system, [
            'name',
            'kernel_family',
            'icon_source',
            'icon_value',
            'icon_file',
        ]),
        inheritedIcon,
        openSystem,
        saveSystem,
        versionOpen,
        adding,
        version: fields(version, ['version']),
        openVersion,
        saveVersion,
        removingOpen,
        askRemoveVersion,
        removeDescription,
        removeVersion,
        systemDeleteDescription,
        inUse,
        remove,
        kernelFamilyLabels,
        versionLabel,
    };
}

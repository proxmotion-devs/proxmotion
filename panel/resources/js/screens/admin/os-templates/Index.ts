import { fields } from '../infrastructure';
import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import {
    findVersion,
    suggestedName,
    versionLabel,
    versionOptions,
} from '@/lib/osTemplates';
import type { OperatingSystem } from '@/lib/osTemplates';
import { osIconFields, submitWithIcon } from '@/lib/osIcons';
import type { OsIconPreset } from '@/lib/osIcons';
import { destroy, store, update } from '@/routes/admin/os-templates';
import type {
    CloneMode,
    OsPlatform,
    OsTemplate,
    ProxmoxTemplate,
} from '@/types/admin';
import type { ContainerArchive, ContainerTemplate } from '@/lib/osTemplates';

/** Proxmox templates no OS template uses yet, one entry per name. */
export type FoundTemplate = {
    name: string;
    proxmox_template_ids: number[];
    places: string[];
    /** The name and, when the list has it, the version the template name points to. */
    guess: {
        name: string;
        operating_system_version_id: number | null;
        platform: OsPlatform | null;
    };
};
export type Props = {
    templates: OsTemplate[];
    proxmoxTemplates: ProxmoxTemplate[];
    found: FoundTemplate[];
    systems: OperatingSystem[];
    section: 'vm' | 'lxc' | 'systems';
    /** The built-in icons (docs/adr/0114). */
    iconPresets: OsIconPreset[];
    containerTemplates: ContainerTemplate[];
    containerArchives: ContainerArchive[];
};

export function useIndex(props: Readonly<Props>) {
    // The same image usually has the same name on every node and cluster, so
    // templates are picked by name: one tick maps all of them.
    const templatesByName = computed(() => {
        const groups = new Map<string, ProxmoxTemplate[]>();

        for (const template of props.proxmoxTemplates) {
            const name = template.name ?? `#${template.vmid}`;
            groups.set(name, [...(groups.get(name) ?? []), template]);
        }

        return [...groups.entries()].map(([name, templates]) => ({
            name,
            templates,
            ids: templates.map((template) => template.id),
        }));
    });

    const mappedLabel = (template: OsTemplate) =>
        props.proxmoxTemplates
            .filter((candidate) =>
                template.proxmox_template_ids.includes(candidate.id),
            )
            .map((candidate) => `${candidate.cluster} #${candidate.vmid}`)
            .join(', ');

    /** "Ubuntu 24.04" from the list, else what the template copied. */
    const systemOf = (template: OsTemplate) => {
        const found = findVersion(
            props.systems,
            template.operating_system_version_id,
        );

        return found
            ? versionLabel(found.system, found.version.version)
            : `${template.distribution} ${template.version}`;
    };

    const platform = ref<OsPlatform | null>(null);
    const platformOptions = computed(() => [
        { value: 'linux' as const, label: trans('Linux / FreeBSD') },
        { value: 'windows' as const, label: 'Windows' },
    ]);
    const osOptions = computed(() =>
        versionOptions(
            props.systems.filter(
                (system) => system.platform === platform.value,
            ),
        ),
    );

    // docs/adr/0027: linked clones are faster but depend on the template.
    const cloneModeOptions = computed(() => [
        {
            value: 'full' as CloneMode,
            label: trans('Full clone (independent copy)'),
        },
        {
            value: 'linked' as CloneMode,
            label: trans('Linked clone (faster, shares the template disk)'),
        },
    ]);

    const dialogOpen = ref(false);
    const editing = ref<OsTemplate | null>(null);

    const form = useForm({
        name: '',
        operating_system_version_id: null as number | null,
        is_active: true,
        clone_mode: 'full' as CloneMode,
        sort_order: 0,
        proxmox_template_ids: [] as number[],
        ...osIconFields(),
    });
    const canSubmit = computed(() =>
        osOptions.value.some(
            (option) => option.value === form.operating_system_version_id,
        ),
    );

    function changePlatform(value: OsPlatform | null) {
        if (platform.value !== value) {
            platform.value = value;
            form.operating_system_version_id = null;
            form.clearErrors('operating_system_version_id');
        }
    }

    /** The icon of the chosen system, which a template without its own shows. */
    const inheritedIcon = computed(
        () =>
            findVersion(props.systems, form.operating_system_version_id)?.system
                .icon ?? null,
    );

    const suggestion = () => {
        const found = findVersion(
            props.systems,
            form.operating_system_version_id,
        );

        return found ? suggestedName(found.system, found.version.version) : '';
    };
    // The name follows the system while it is still the one suggested for it.
    let suggested = '';

    watch(
        () => form.operating_system_version_id,
        () => {
            const next = suggestion();

            if (form.name === '' || form.name === suggested) {
                form.name = next;
            }

            suggested = next;
        },
    );

    const openForm = (
        template: OsTemplate | null,
        found: FoundTemplate | null = null,
    ) => {
        editing.value = template;
        platform.value = template?.platform ?? found?.guess.platform ?? null;
        form.clearErrors();
        form.defaults({
            name: template?.name ?? found?.guess.name ?? '',
            operating_system_version_id:
                template?.operating_system_version_id ??
                found?.guess.operating_system_version_id ??
                null,
            is_active: template?.is_active ?? true,
            clone_mode: template?.clone_mode ?? 'full',
            sort_order: template?.sort_order ?? 0,
            proxmox_template_ids: [
                ...(template?.proxmox_template_ids ??
                    found?.proxmox_template_ids ??
                    []),
            ],
            ...osIconFields(template),
        });
        form.reset();
        suggested = suggestion();
        dialogOpen.value = true;
    };

    const groupState = (ids: number[]): boolean | 'indeterminate' => {
        const picked = ids.filter((id) =>
            form.proxmox_template_ids.includes(id),
        );

        if (picked.length === 0) {
            return false;
        }

        return picked.length === ids.length ? true : 'indeterminate';
    };

    const toggleGroup = (ids: number[], value: boolean | 'indeterminate') => {
        const others = form.proxmox_template_ids.filter(
            (id) => !ids.includes(id),
        );
        form.proxmox_template_ids =
            value === true ? [...others, ...ids] : others;
    };

    // The template being compared with /etc/os-release of one of its servers (docs/adr/0024 §8).
    const checking = ref<OsTemplate | null>(null);
    const checkOpen = computed({
        get: () => checking.value !== null,
        set: (value: boolean) => {
            if (!value) {
                checking.value = null;
            }
        },
    });

    const submit = () => {
        if (form.processing || !canSubmit.value) return;
        if (!canSubmit.value) {
            return;
        }

        submitWithIcon(
            form,
            editing.value ? update(editing.value.uuid) : store(),
            {
                preserveScroll: true,
                onSuccess: () => (dialogOpen.value = false),
            },
        );
    };
    const remove = (uuid: string, finish: () => void) =>
        router.visit(destroy(uuid), { preserveScroll: true, onFinish: finish });
    return {
        templatesByName,
        mappedLabel,
        systemOf,
        platform,
        platformOptions,
        osOptions,
        cloneModeOptions,
        dialogOpen,
        editing,
        remove,
        form: fields(form, [
            'name',
            'operating_system_version_id',
            'is_active',
            'clone_mode',
            'sort_order',
            'proxmox_template_ids',
            'icon_source',
            'icon_value',
            'icon_file',
        ]),
        inheritedIcon,
        canSubmit,
        changePlatform,
        openForm,
        groupState,
        toggleGroup,
        checking,
        checkOpen,
        submit,
    };
}

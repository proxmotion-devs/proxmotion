import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { versionOptions } from '@/lib/osTemplates';
import type {
    ContainerArchive,
    ContainerTemplate,
    OperatingSystem,
} from '@/lib/osTemplates';
import { destroy, store, update } from '@/routes/admin/container-templates';
import { fields } from '../infrastructure';

export type ContainerTemplatesProps = {
    archives: ContainerArchive[];
    templates: ContainerTemplate[];
    systems: OperatingSystem[];
};
export function useContainerTemplates(
    props: Readonly<ContainerTemplatesProps>,
) {
    const open = ref(false);
    const editing = ref<ContainerTemplate | null>(null);
    const fromArchive = ref<ContainerArchive | null>(null);
    const form = useForm({
        name: '',
        operating_system_version_id: null as number | null,
        is_active: true,
        archive_ids: [] as number[],
    });

    const catalogVersions = computed(() => versionOptions(props.systems));
    const versions = computed(() =>
        versionOptions(props.systems.filter((system) => system.supports_lxc)),
    );
    const eligibleVersionIds = computed(
        () => new Set(versions.value.map((version) => version.value)),
    );
    const canSubmit = computed(
        () =>
            form.operating_system_version_id !== null &&
            eligibleVersionIds.value.has(form.operating_system_version_id),
    );
    const archivesById = computed(
        () => new Map(props.archives.map((archive) => [archive.id, archive])),
    );
    const found = computed(() => {
        const mapped = new Set(
            props.templates.flatMap((template) => template.archive_ids),
        );
        return props.archives.filter((archive) => !mapped.has(archive.id));
    });
    const templateOptions = computed(() =>
        props.templates.map((template) => ({
            value: template.uuid,
            label: template.name,
        })),
    );
    const archiveOptions = computed(() =>
        props.archives.filter(
            (archive) =>
                archive.status === 'available' ||
                form.archive_ids.includes(archive.id),
        ),
    );
    const status = {
        available: { tone: 'success', label: 'Available' },
        missing: { tone: 'danger', label: 'Missing' },
        unverified: { tone: 'warning', label: 'Unverified' },
    } as const;

    const filename = (archive: ContainerArchive) =>
        archive.volume.split('/').at(-1) ?? archive.volume;
    const place = (archive: ContainerArchive) =>
        `${archive.cluster} / ${archive.node} / ${archive.storage}`;

    function setArchive(archive: ContainerArchive, selected: boolean) {
        if (!selected) {
            form.archive_ids = form.archive_ids.filter(
                (id) => id !== archive.id,
            );
            return;
        }

        form.archive_ids = [
            ...form.archive_ids.filter(
                (id) => archivesById.value.get(id)?.node_id !== archive.node_id,
            ),
            archive.id,
        ];
    }

    function selectTemplate(uuid: string | null) {
        const template =
            props.templates.find((item) => item.uuid === uuid) ?? null;
        editing.value = template;
        form.clearErrors();
        form.name = template?.name ?? '';
        const version = template?.operating_system_version_id;
        form.operating_system_version_id =
            version !== undefined && eligibleVersionIds.value.has(version)
                ? version
                : null;
        form.is_active = template?.is_active ?? true;
        form.archive_ids = [...(template?.archive_ids ?? [])];
        if (fromArchive.value) {
            setArchive(fromArchive.value, true);
        }
    }

    function openForm(
        template: ContainerTemplate | null = null,
        archive: ContainerArchive | null = null,
    ) {
        fromArchive.value = archive;
        selectTemplate(template?.uuid ?? null);
        open.value = true;
    }

    function save() {
        if (form.processing || !canSubmit.value) {
            return;
        }

        form.submit(editing.value ? update(editing.value.uuid) : store(), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    }

    const remove = (uuid: string, finish: () => void) =>
        router.visit(destroy(uuid), { preserveScroll: true, onFinish: finish });
    return {
        open,
        editing,
        fromArchive,
        form: fields(form, [
            'name',
            'operating_system_version_id',
            'is_active',
            'archive_ids',
        ]),
        catalogVersions,
        versions,
        eligibleVersionIds,
        canSubmit,
        found,
        templateOptions,
        archiveOptions,
        status,
        filename,
        place,
        setArchive,
        selectTemplate,
        openForm,
        save,
        remove,
    };
}

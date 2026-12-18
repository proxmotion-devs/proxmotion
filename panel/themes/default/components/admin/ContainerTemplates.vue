<script setup lang="ts">
import { Pencil, Plus } from '@lucide/vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Link } from '@inertiajs/vue3';
import {
    useContainerTemplates,
    type ContainerTemplatesProps,
    catalogLinks,
} from '@proxmotion/theme-sdk';

const props = defineProps<ContainerTemplatesProps>();

const {
    open,
    editing,
    fromArchive,
    form,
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
} = useContainerTemplates(props);
</script>

<template>
    <section class="flex flex-col gap-3 rounded-xl border border-dashed p-4">
        <div>
            <h3 class="font-medium">{{ $t('Found on Proxmox') }}</h3>
            <p class="text-sm text-muted-foreground">
                {{ $t('LXC archives are discovered during cluster sync.') }}
            </p>
        </div>
        <ul v-if="found.length" class="divide-y">
            <li
                v-for="archive in found"
                :key="archive.id"
                class="flex flex-wrap items-center justify-between gap-2 py-2"
            >
                <div class="min-w-0">
                    <p class="text-sm font-medium break-all">
                        {{ filename(archive) }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ place(archive) }}
                    </p>
                </div>
                <StatusBadge
                    v-if="archive.status !== 'available'"
                    v-bind="status[archive.status]"
                />
                <Button
                    v-else
                    variant="outline"
                    size="sm"
                    @click="openForm(null, archive)"
                >
                    <Plus class="size-4" />
                    {{ $t('Add') }}
                </Button>
            </li>
        </ul>
        <p v-else class="text-sm text-muted-foreground">
            {{ $t('No unmapped LXC archives were found.') }}
        </p>
    </section>

    <section class="flex flex-col gap-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-medium">{{ $t('LXC templates') }}</h3>
            <Button @click="openForm()"
                ><Plus class="size-4" /> {{ $t('Add LXC template') }}</Button
            >
        </div>
        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-left text-sm">
                <thead class="border-b bg-muted/40 text-muted-foreground">
                    <tr>
                        <th scope="col" class="p-3">{{ $t('Name') }}</th>
                        <th scope="col" class="p-3">
                            {{ $t('Operating system') }}
                        </th>
                        <th scope="col" class="p-3">
                            {{ $t('LXC archives') }}
                        </th>
                        <th scope="col" class="p-3 text-right">
                            {{ $t('Actions') }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="template in templates"
                        :key="template.uuid"
                        class="align-top"
                    >
                        <td class="p-3">
                            <span class="font-medium">{{ template.name }}</span>
                            <StatusBadge
                                v-if="!template.is_active"
                                class="ml-2"
                                tone="neutral"
                                label="Inactive"
                            />
                        </td>
                        <td class="p-3">
                            {{
                                catalogVersions.find(
                                    (option) =>
                                        option.value ===
                                        template.operating_system_version_id,
                                )?.label
                            }}
                            <StatusBadge
                                v-if="
                                    !eligibleVersionIds.has(
                                        template.operating_system_version_id,
                                    )
                                "
                                class="ml-2"
                                tone="warning"
                                label="Unsupported for LXC"
                            />
                        </td>
                        <td class="space-y-1 p-3">
                            <div
                                v-for="archive in archives.filter((item) =>
                                    template.archive_ids.includes(item.id),
                                )"
                                :key="archive.id"
                                class="flex flex-wrap items-center gap-2"
                            >
                                <div class="min-w-0">
                                    <p class="break-all">
                                        {{ filename(archive) }}
                                    </p>
                                    <p class="text-xs text-muted-foreground">
                                        {{ place(archive) }}
                                    </p>
                                </div>
                                <StatusBadge v-bind="status[archive.status]" />
                            </div>
                        </td>
                        <td class="p-3">
                            <div class="flex justify-end gap-1">
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    :aria-label="$t('Edit')"
                                    @click="openForm(template)"
                                >
                                    <Pencil class="size-4" />
                                </Button>
                                <DeletePrompt
                                    :submit="
                                        (finish) =>
                                            remove(template.uuid, finish)
                                    "
                                    :name="template.name"
                                    description="Existing containers keep their installation archive."
                                />
                            </div>
                        </td>
                    </tr>
                    <tr v-if="templates.length === 0">
                        <td
                            colspan="4"
                            class="p-6 text-center text-muted-foreground"
                        >
                            {{ $t('No LXC templates yet.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <FormDialog
        v-model:open="open"
        :title="editing ? 'Edit LXC template' : 'Add LXC template'"
        :processing="form.processing"
        :submit-disabled="!canSubmit"
        @submit="save"
    >
        <FormField
            v-if="fromArchive && templateOptions.length"
            label="Add archive to"
            for="lxc-catalog-entry"
        >
            <NativeSelect
                id="lxc-catalog-entry"
                :model-value="editing?.uuid ?? ''"
                :options="[
                    { value: '', label: $t('New LXC template') },
                    ...templateOptions,
                ]"
                @update:model-value="selectTemplate"
            />
        </FormField>
        <FormField
            label="Operating system version"
            for="lxc-catalog-version"
            :error="form.errors.operating_system_version_id"
        >
            <NativeSelect
                id="lxc-catalog-version"
                v-model="form.operating_system_version_id"
                :options="versions"
                :disabled="versions.length === 0"
                placeholder="Choose an operating system version."
                required
            />
            <p
                v-if="versions.length === 0"
                class="text-sm text-muted-foreground"
            >
                {{ $t('No operating system versions are available for LXC.') }}
                <Link
                    :href="catalogLinks.templates('systems')"
                    class="underline"
                >
                    {{ $t('Operating systems') }}
                </Link>
            </p>
        </FormField>
        <FormField
            label="Name"
            for="lxc-catalog-name"
            :error="form.errors.name"
        >
            <Input id="lxc-catalog-name" v-model="form.name" required />
        </FormField>
        <FormField
            label="LXC archives"
            :error="form.errors.archive_ids"
            hint="Choose one archive per node. Selecting another archive on the same node replaces its mapping."
        >
            <div
                v-if="archiveOptions.length"
                class="max-h-56 divide-y overflow-y-auto rounded-md border"
            >
                <Label
                    v-for="archive in archiveOptions"
                    :key="archive.id"
                    class="flex items-start gap-2 p-3"
                >
                    <Checkbox
                        :model-value="form.archive_ids.includes(archive.id)"
                        @update:model-value="
                            setArchive(archive, $event === true)
                        "
                    />
                    <span class="min-w-0">
                        <span class="block break-all">{{
                            filename(archive)
                        }}</span>
                        <span class="block text-xs text-muted-foreground">{{
                            place(archive)
                        }}</span>
                    </span>
                    <StatusBadge
                        v-if="archive.status !== 'available'"
                        class="ml-auto"
                        v-bind="status[archive.status]"
                    />
                </Label>
            </div>
            <p v-else class="text-sm text-muted-foreground">
                {{
                    $t(
                        'No LXC archives are available. Add an archive in Proxmox and sync the cluster.',
                    )
                }}
            </p>
        </FormField>
        <Label class="flex items-center gap-2"
            ><Checkbox v-model="form.is_active" /> {{ $t('Active') }}</Label
        >
    </FormDialog>
</template>

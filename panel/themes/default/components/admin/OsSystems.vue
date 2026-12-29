<script setup lang="ts">
import { Pencil, Plus, X } from '@lucide/vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import OsIcon from '@/components/admin/OsIcon.vue';
import OsIconPicker from '@/components/admin/OsIconPicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    useOperatingSystems,
    type OperatingSystem,
    type OsIconPickerProps,
} from '@proxmotion/theme-sdk';

/**
 * The administrators' operating systems and their versions (docs/adr/0026):
 * OS templates are of one of these versions, and apps are ticked for them.
 */
defineProps<{
    systems: OperatingSystem[];
    iconPresets: OsIconPickerProps['presets'];
}>();

const {
    familyOptions,
    systemOpen,
    editing,
    system,
    inheritedIcon,
    openSystem,
    saveSystem,
    versionOpen,
    adding,
    version,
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
} = useOperatingSystems();
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border p-4"
        data-test="os-systems"
    >
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h3 class="font-medium">{{ $t('Operating systems') }}</h3>
                <p class="text-sm text-muted-foreground">
                    {{
                        $t(
                            'Your list: add a system, then its versions. OS templates and apps use these versions.',
                        )
                    }}
                    <template v-if="systems.some(inUse)">
                        {{
                            $t(
                                'Versions an OS template uses cannot be deleted.',
                            )
                        }}
                    </template>
                </p>
            </div>
            <Button
                variant="outline"
                size="sm"
                data-test="add-system"
                @click="openSystem(null)"
            >
                <Plus class="h-4 w-4" />
                {{ $t('Add operating system') }}
            </Button>
        </div>

        <p
            v-if="systems.length === 0"
            class="rounded-lg border border-dashed p-3 text-sm text-muted-foreground"
        >
            {{
                $t(
                    'No operating systems yet. Add one, for example Ubuntu, then its versions.',
                )
            }}
        </p>
        <ul v-else class="flex flex-col divide-y">
            <li
                v-for="entry in systems"
                :key="entry.id"
                class="flex flex-wrap items-center gap-x-4 gap-y-2 py-2"
                :data-test="`os-system-${entry.id}`"
            >
                <div class="flex min-w-32 items-center gap-2.5">
                    <OsIcon :icon="entry.icon" class="size-7" />
                    <div>
                        <div class="text-sm font-medium">{{ entry.name }}</div>
                        <div class="text-xs text-muted-foreground">
                            {{ kernelFamilyLabels[entry.kernel_family] }}
                        </div>
                    </div>
                </div>
                <div class="flex flex-1 flex-wrap items-center gap-1.5">
                    <span
                        v-for="item in entry.versions"
                        :key="item.id"
                        class="inline-flex h-8 items-stretch overflow-hidden rounded-md border bg-muted/40 text-sm tabular-nums"
                        :data-test="`version-${item.id}`"
                    >
                        <span class="flex items-center px-2.5">{{
                            item.version
                        }}</span>
                        <button
                            v-if="item.templates === 0"
                            type="button"
                            class="flex w-8 items-center justify-center border-l text-muted-foreground outline-none hover:bg-destructive/10 hover:text-destructive focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:ring-inset"
                            :aria-label="
                                $t('Delete :name', {
                                    name: versionLabel(entry, item.version),
                                })
                            "
                            :title="
                                $t('Delete :name', {
                                    name: versionLabel(entry, item.version),
                                })
                            "
                            :data-test="`remove-version-${item.id}`"
                            @click="askRemoveVersion(entry, item)"
                        >
                            <X class="size-4" />
                        </button>
                    </span>
                    <Button
                        variant="ghost"
                        size="sm"
                        :data-test="`add-version-${entry.id}`"
                        @click="openVersion(entry)"
                    >
                        <Plus class="size-4" />
                        {{ $t('Version') }}
                    </Button>
                </div>
                <div class="flex gap-1">
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="$t('Edit :name', { name: entry.name })"
                        @click="openSystem(entry)"
                    >
                        <Pencil class="h-4 w-4" />
                    </Button>
                    <DeletePrompt
                        :submit="(finish) => remove(entry.id, finish)"
                        :name="entry.name"
                        :description="systemDeleteDescription(entry)"
                        :description-params="{ count: String(entry.apps) }"
                    />
                </div>
            </li>
        </ul>
    </section>

    <FormDialog
        v-model:open="systemOpen"
        :title="editing ? 'Edit operating system' : 'Add operating system'"
        :processing="system.processing"
        :submit-disabled="system.kernel_family === null"
        @submit="saveSystem"
    >
        <FormField label="Name" for="system-name" :error="system.errors.name">
            <Input
                id="system-name"
                v-model="system.name"
                required
                placeholder="Ubuntu"
            />
        </FormField>
        <FormField
            label="Kernel family"
            for="system-kernel-family"
            :error="system.errors.kernel_family"
            :hint="
                editing && inUse(editing)
                    ? 'Move the templates to another operating system to change their kernel family.'
                    : 'Selects the default VM scripts and determines LXC eligibility.'
            "
        >
            <NativeSelect
                id="system-kernel-family"
                v-model="system.kernel_family"
                :options="familyOptions"
                placeholder="Choose a kernel family"
                :disabled="editing !== null && inUse(editing)"
                required
            />
        </FormField>
        <OsIconPicker
            :form="system"
            :presets="iconPresets"
            :current="editing"
            :inherited="inheritedIcon"
        />
    </FormDialog>

    <ConfirmDialog
        v-model:open="removingOpen"
        title="Delete this version?"
        :description="removeDescription"
        confirm-label="Delete version"
        destructive
        @confirm="removeVersion"
    />

    <FormDialog
        v-model:open="versionOpen"
        title="Add version"
        :processing="version.processing"
        @submit="saveVersion"
    >
        <p class="text-sm font-medium">{{ adding?.name }}</p>
        <FormField
            label="Version"
            for="system-version"
            :error="version.errors.version"
        >
            <Input
                id="system-version"
                v-model="version.version"
                required
                placeholder="24.04"
            />
        </FormField>
    </FormDialog>
</template>

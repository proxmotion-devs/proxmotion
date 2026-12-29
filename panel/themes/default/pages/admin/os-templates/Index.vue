<script setup lang="ts">
import {
    type OsTemplatesProps as Props,
    useOsTemplates,
    catalogLinks,
    screenLinks,
} from '@proxmotion/theme-sdk';
import SearchFocus from '@/components/admin/SearchFocus.vue';
import { Head, Link } from '@inertiajs/vue3';
import { FileCode, Pencil, Plus, ScanSearch } from '@lucide/vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import GuideBox from '@/components/admin/GuideBox.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import OsIcon from '@/components/admin/OsIcon.vue';
import OsIconPicker from '@/components/admin/OsIconPicker.vue';
import OsReleaseCheckDialog from '@/components/admin/OsReleaseCheckDialog.vue';
import OsSystems from '@/components/admin/OsSystems.vue';
import ContainerTemplates from '@/components/admin/ContainerTemplates.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'OS templates', href: catalogLinks.templates() },
        ],
    },
});

const props = defineProps<Props>();
const {
    templatesByName,
    remove,
    mappedLabel,
    systemOf,
    platform,
    platformOptions,
    osOptions,
    cloneModeOptions,
    dialogOpen,
    editing,
    form,
    inheritedIcon,
    canSubmit,
    changePlatform,
    openForm,
    groupState,
    toggleGroup,
    checking,
    checkOpen,
    submit,
} = useOsTemplates(props);
</script>

<template>
    <SearchFocus />
    <Head title="OS templates" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="OS templates"
                description="Manage operating systems and their installation sources for virtual machines and containers."
            />
            <Button v-if="section === 'vm'" @click="openForm(null)">
                <Plus class="h-4 w-4" />
                {{ $t('Add VM template') }}
            </Button>
        </div>

        <nav
            class="flex gap-1 overflow-x-auto border-b"
            :aria-label="$t('OS templates')"
        >
            <Link
                v-for="item in [
                    { value: 'vm', label: 'VM templates' },
                    { value: 'lxc', label: 'LXC templates' },
                    { value: 'systems', label: 'Operating systems' },
                ]"
                :key="item.value"
                :href="catalogLinks.templates(item.value)"
                :aria-current="section === item.value ? 'page' : undefined"
                class="shrink-0 border-b-2 border-transparent px-3 py-2 text-sm font-medium text-muted-foreground hover:text-foreground aria-[current=page]:border-foreground aria-[current=page]:text-foreground"
            >
                {{ $t(item.label) }}
            </Link>
        </nav>

        <OsSystems
            v-if="section === 'systems'"
            :systems="systems"
            :icon-presets="iconPresets"
        />
        <ContainerTemplates
            v-if="section === 'lxc'"
            :templates="containerTemplates"
            :archives="containerArchives"
            :systems="systems"
        />
        <GuideBox
            v-if="section === 'vm'"
            id="os-templates"
            title="How to add an OS template"
            topic="template-guide"
        >
            <ol>
                <li>
                    {{
                        $t(
                            'In Proxmox, download the installer ISO: node, storage, ISO Images, Download from URL.',
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'Create a VM with QEMU Agent ticked and install a minimal system: one root partition, no swap, no LVM.',
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'Install cloud-init (Windows: Cloudbase-Init) and the guest agent, add a CloudInit drive and convert the VM to a template. The guide in Help has every step for Linux, Windows and FreeBSD.',
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            "Put it in the panel's resource pool and sync the cluster.",
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'Under Found on Proxmox, click Add to review the suggested platform and version. You can also use Add VM template and select the Proxmox templates yourself.',
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'Add the system and its version under Operating systems if they are missing, then pick the version in the template. On the Apps page, tick the versions each app runs on.',
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'Keep it inactive, create a test server from it, and use Check against a server (the magnifier) to confirm what the server really runs. Then activate it for customers.',
                        )
                    }}
                </li>
            </ol>
        </GuideBox>

        <section
            v-if="section === 'vm' && found.length"
            class="flex flex-col gap-3 rounded-xl border border-dashed p-4"
            data-test="found-templates"
        >
            <div>
                <h3 class="font-medium">{{ $t('Found on Proxmox') }}</h3>
                <p class="text-sm text-muted-foreground">
                    {{
                        $t(
                            'VM templates that are not offered yet. Add one to check the suggested name and system, then save.',
                        )
                    }}
                </p>
            </div>
            <ul class="flex flex-col divide-y">
                <li
                    v-for="item in found"
                    :key="item.name"
                    class="flex flex-wrap items-center justify-between gap-2 py-2"
                >
                    <div class="min-w-0">
                        <div class="text-sm font-medium">
                            {{ item.name }}
                            <span
                                v-if="
                                    item.guess.operating_system_version_id !==
                                    null
                                "
                                class="font-normal text-muted-foreground"
                                >→ {{ item.guess.name }}</span
                            >
                        </div>
                        <div class="font-mono text-xs text-muted-foreground">
                            {{ item.places.join(', ') }}
                        </div>
                    </div>
                    <Button
                        variant="outline"
                        size="sm"
                        @click="openForm(null, item)"
                    >
                        <Plus class="h-4 w-4" />
                        {{ $t('Add') }}
                    </Button>
                </li>
            </ul>
        </section>

        <div v-if="section === 'vm'" class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-3 font-medium">{{ $t('Name') }}</th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('System') }}
                        </th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Proxmox templates') }}
                        </th>
                        <th class="px-4 py-3">
                            <span class="sr-only">{{ $t('Actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="template in templates"
                        :key="template.uuid"
                        :data-search-key="template.uuid"
                        class="border-t"
                    >
                        <td class="px-4 py-3">
                            <span class="font-medium">{{ template.name }}</span>
                            <StatusBadge
                                v-if="!template.is_active"
                                tone="neutral"
                                label="Inactive"
                                class="ml-2"
                            />
                            <StatusBadge
                                v-if="template.clone_mode === 'linked'"
                                tone="neutral"
                                label="Linked clones"
                                class="ml-2"
                            />
                        </td>
                        <td class="px-4 py-3">
                            <span class="flex items-center gap-2">
                                <OsIcon :icon="template.icon" />
                                {{ systemOf(template) }}
                            </span>
                        </td>
                        <td class="px-4 py-3 font-mono text-xs">
                            <span v-if="template.proxmox_template_ids.length">{{
                                mappedLabel(template)
                            }}</span>
                            <StatusBadge
                                v-else
                                tone="warning"
                                label="Not mapped"
                            />
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-1">
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    as-child
                                    :aria-label="
                                        $t('Scripts of :name', {
                                            name: template.name,
                                        })
                                    "
                                    :title="$t('Scripts')"
                                >
                                    <Link
                                        :href="
                                            catalogLinks.scripts(template.uuid)
                                        "
                                    >
                                        <FileCode class="h-4 w-4" />
                                    </Link>
                                </Button>
                                <Button
                                    v-if="template.platform === 'linux'"
                                    variant="ghost"
                                    size="icon"
                                    :aria-label="
                                        $t('Check :name against a server', {
                                            name: template.name,
                                        })
                                    "
                                    :title="$t('Check against a server')"
                                    :data-test="`check-${template.uuid}`"
                                    @click="checking = template"
                                >
                                    <ScanSearch class="h-4 w-4" />
                                </Button>
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    :aria-label="
                                        $t('Edit :name', {
                                            name: template.name,
                                        })
                                    "
                                    @click="openForm(template)"
                                >
                                    <Pencil class="h-4 w-4" />
                                </Button>
                                <DeletePrompt
                                    :submit="
                                        (finish) =>
                                            remove(template.uuid, finish)
                                    "
                                    :name="template.name"
                                />
                            </div>
                        </td>
                    </tr>
                    <tr v-if="templates.length === 0">
                        <td
                            colspan="4"
                            class="px-4 py-10 text-center text-muted-foreground"
                        >
                            {{ $t('No OS templates yet.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <FormDialog
        v-model:open="dialogOpen"
        :title="editing ? 'Edit VM template' : 'Add VM template'"
        :processing="form.processing"
        :submit-disabled="!canSubmit"
        @submit="submit"
    >
        <FormField label="Platform" for="vm-platform">
            <NativeSelect
                id="vm-platform"
                :model-value="platform"
                :options="platformOptions"
                placeholder="Choose a platform"
                data-test="vm-platform"
                @update:model-value="changePlatform"
            />
        </FormField>
        <FormField
            label="Operating system version"
            for="os"
            :error="form.errors.operating_system_version_id"
        >
            <NativeSelect
                id="os"
                v-model="form.operating_system_version_id"
                :options="osOptions"
                :disabled="platform === null || osOptions.length === 0"
                placeholder="Choose a version"
                data-test="os-choice"
            />
            <p
                v-if="platform && osOptions.length === 0"
                class="text-sm text-muted-foreground"
            >
                {{
                    $t(
                        'No operating system versions are available for this platform.',
                    )
                }}
                <Link
                    :href="catalogLinks.templates('systems')"
                    class="underline"
                >
                    {{ $t('Operating systems') }}
                </Link>
            </p>
        </FormField>
        <FormField label="Name" for="name" :error="form.errors.name">
            <Input
                id="name"
                v-model="form.name"
                required
                placeholder="Ubuntu 24.04 LTS"
            />
        </FormField>

        <div class="grid gap-2">
            <Label>{{ $t('Proxmox templates') }}</Label>
            <p class="text-xs text-muted-foreground">
                {{
                    $t(
                        'Tick the VM template with this system. Templates with the same name on other nodes and clusters are picked with it.',
                    )
                }}
            </p>
            <p
                v-if="proxmoxTemplates.length === 0"
                class="rounded-lg border border-dashed p-3 text-sm text-muted-foreground"
            >
                {{
                    $t(
                        'No VM templates found yet. Create a cloud-init template on Proxmox and sync the cluster.',
                    )
                }}
                <Link
                    :href="screenLinks.clusters()"
                    class="font-medium underline"
                    >{{ $t('Clusters') }}</Link
                >
            </p>
            <div v-else class="flex flex-col divide-y rounded-lg border">
                <Label
                    v-for="group in templatesByName"
                    :key="group.name"
                    class="flex items-start gap-3 p-3 font-normal"
                >
                    <Checkbox
                        class="mt-0.5"
                        :model-value="groupState(group.ids)"
                        @update:model-value="
                            (value) => toggleGroup(group.ids, value)
                        "
                    />
                    <span class="flex flex-col gap-0.5">
                        <span>{{ group.name }}</span>
                        <span class="font-mono text-xs text-muted-foreground">
                            {{
                                group.templates
                                    .map(
                                        (template) =>
                                            `${template.cluster} / ${template.node} #${template.vmid}`,
                                    )
                                    .join(', ')
                            }}
                        </span>
                    </span>
                </Label>
            </div>
            <p
                v-if="form.errors.proxmox_template_ids"
                class="text-sm text-status-danger-text"
            >
                {{ form.errors.proxmox_template_ids }}
            </p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <Label class="flex items-center gap-3 font-normal">
                <Checkbox v-model="form.is_active" />
                {{ $t('Active (offered to customers)') }}
            </Label>
            <FormField
                label="Sort order"
                for="sort_order"
                :error="form.errors.sort_order"
            >
                <Input
                    id="sort_order"
                    v-model.number="form.sort_order"
                    type="number"
                    min="0"
                />
            </FormField>
        </div>
        <FormField
            label="Clone method"
            for="clone_mode"
            :error="form.errors.clone_mode"
            hint="How new and reinstalled servers are copied from the Proxmox template. A linked clone is made only when the server goes on the storage the template disk is on and that storage supports it (thin LVM, ZFS, Ceph RBD, qcow2 files); otherwise a full clone is made and the task says why. While linked clones use a Proxmox template, it cannot be deleted."
        >
            <NativeSelect
                id="clone_mode"
                v-model="form.clone_mode"
                :options="cloneModeOptions"
            />
        </FormField>
        <OsIconPicker
            :form="form"
            :presets="iconPresets"
            :current="editing"
            :inherited="inheritedIcon"
        />
    </FormDialog>
    <OsReleaseCheckDialog
        v-if="checking"
        v-model:open="checkOpen"
        :template="checking"
    />
</template>

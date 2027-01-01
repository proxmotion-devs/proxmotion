<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import {
    deviceStatus,
    overview,
    screenLinks,
    useExtension,
    useFormatters,
    type ExtensionProps,
} from '@proxmotion/theme-sdk';
import Heading from '@/components/Heading.vue';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import ExtensionDeviceForm from '@/components/admin/ExtensionDeviceForm.vue';
import ExtensionFacts from '@/components/admin/ExtensionFacts.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import Notice from '@/components/admin/Notice.vue';
import Pagination from '@/components/admin/Pagination.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

/** One extension and the devices it reads (docs/adr/0109 §9). */
const props = defineProps<ExtensionProps>();
const {
    categories,
    states,
    pending,
    busy,
    refusal,
    adding,
    uninstalling,
    goingBack,
    deleting,
    typed,
    canDelete,
    modulePages,
    hasDevices,
    add,
    setEnabled,
    writeAgain,
    askRollback,
    goBack,
    askUninstall,
    uninstall,
    askDelete,
    deleteHistory,
} = useExtension(props);
const { healthLabel, healthTone } = overview;
const { formatDateTime } = useFormatters();
</script>

<template>
    <Head :title="extension.name" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h1
                        class="text-xl font-semibold tracking-tight wrap-anywhere"
                    >
                        {{ extension.name }} {{ extension.version }}
                    </h1>
                    <StatusBadge
                        :tone="states[extension.state].tone"
                        :label="states[extension.state].label"
                    />
                </div>
                <p
                    v-if="extension.details"
                    class="text-sm wrap-anywhere text-muted-foreground"
                >
                    {{ extension.details.publisher }} ·
                    {{ $t(categories[extension.details.category]) }}
                </p>
            </div>
            <Button
                v-if="manage && extension.state === 'damaged'"
                type="button"
                :disabled="pending !== null"
                @click="writeAgain"
            >
                <Spinner v-if="busy('repair')" />
                {{ $t('Write the files again') }}
            </Button>
        </div>

        <Notice v-if="refusal" tone="danger" role="alert">
            {{ refusal }}
        </Notice>
        <Notice
            v-if="extension.problem"
            :tone="
                ['damaged', 'untrusted'].includes(extension.state)
                    ? 'danger'
                    : 'warning'
            "
        >
            {{ $t(extension.problem.key, extension.problem.params) }}
        </Notice>
        <Notice v-if="extension.state === 'uninstalled'">
            {{
                $t(
                    'The extension is uninstalled. Its devices are kept without their sign-ins, and so is what was read. Install it again to go on.',
                )
            }}
        </Notice>
        <Notice v-else-if="!extension.enabled">
            {{
                hasDevices
                    ? $t('The extension is disabled: its devices are not read.')
                    : $t('The extension is disabled.')
            }}
        </Notice>

        <section
            v-if="modulePages.length"
            class="flex flex-wrap gap-2"
            :aria-label="$t('Pages')"
        >
            <Button
                v-for="item in modulePages"
                :key="item.href"
                as-child
                variant="outline"
            >
                <Link :href="item.href">{{ item.title }}</Link>
            </Button>
        </section>

        <section
            v-if="hasDevices"
            class="grid min-w-0 gap-3"
            :aria-label="$t('Devices')"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <Heading variant="small" title="Devices" />
                <Button
                    v-if="form"
                    type="button"
                    data-test="add-device"
                    @click="add"
                >
                    {{ $t('Add device') }}
                </Button>
            </div>
            <p
                v-if="devices.data.length === 0"
                role="status"
                class="rounded-lg border p-4 text-sm text-muted-foreground"
            >
                {{ $t('No device yet.') }}
            </p>
            <ul v-else class="divide-y rounded-lg border">
                <li
                    v-for="device in devices.data"
                    :key="device.uuid"
                    class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2 p-4"
                >
                    <div class="min-w-0 flex-1 basis-48">
                        <h3 class="font-medium wrap-anywhere">
                            <Link
                                :href="
                                    screenLinks.extensionDevice(
                                        extension.key,
                                        device.uuid,
                                    )
                                "
                                class="rounded-sm underline-offset-4 outline-none hover:underline focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            >
                                {{ device.name }}
                            </Link>
                        </h3>
                        <p class="text-sm wrap-anywhere text-muted-foreground">
                            <span class="font-mono"
                                >{{ device.host }}:{{ device.port }}</span
                            >
                            <template v-if="device.node">
                                · {{ device.node.name }}
                            </template>
                            <template v-else-if="device.location">
                                · {{ device.location.name }}
                            </template>
                        </p>
                        <p
                            v-if="device.error"
                            class="mt-1 text-sm wrap-anywhere text-status-danger-text"
                        >
                            {{ device.error }}
                        </p>
                    </div>
                    <div class="grid gap-1 sm:justify-items-end">
                        <Link
                            class="rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted disabled:opacity-50"
                            :href="
                                screenLinks.extensionDevice(
                                    extension.key,
                                    device.uuid,
                                )
                            "
                            >{{ $t('View device')
                            }}<span class="sr-only">
                                {{ device.name }}</span
                            ></Link
                        >
                        <div class="flex flex-wrap gap-2">
                            <StatusBadge
                                v-if="device.read_at"
                                :tone="healthTone[device.health]"
                                :label="healthLabel[device.health]"
                            />
                            <StatusBadge v-bind="deviceStatus(device)" />
                        </div>
                        <p
                            v-if="device.read_at"
                            class="text-xs text-muted-foreground"
                        >
                            {{
                                $t('Read :time', {
                                    time: formatDateTime(device.read_at),
                                })
                            }}
                        </p>
                    </div>
                </li>
            </ul>
            <Pagination :paginator="devices" />
        </section>

        <details
            v-if="extension.details"
            class="group min-w-0 rounded-lg border p-4"
        >
            <summary
                class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 [&::-webkit-details-marker]:hidden"
            >
                <h2 class="font-medium">{{ $t('Details') }}</h2>
                <ChevronDown
                    class="size-4 shrink-0 text-muted-foreground transition-transform group-open:rotate-180"
                    aria-hidden="true"
                />
            </summary>
            <div class="mt-3 grid min-w-0 gap-3">
                <p class="text-sm wrap-anywhere">
                    {{ extension.details.description }}
                </p>
                <ExtensionFacts :details="extension.details" />
            </div>
        </details>

        <section
            v-if="manage"
            class="grid min-w-0 gap-3 border-t pt-4"
            :aria-label="$t('Manage extension')"
        >
            <Heading variant="small" title="Manage extension" />
            <Notice
                v-if="extension.previous?.problems.length"
                id="previous-problems"
            >
                {{
                    $t('Version :version cannot be used again:', {
                        version: extension.previous.version,
                    })
                }}
                <span
                    v-for="problem in extension.previous.problems"
                    :key="problem.key"
                    class="block"
                >
                    {{ $t(problem.key, problem.params) }}
                </span>
            </Notice>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="extension.state === 'uninstalled'"
                    type="button"
                    variant="outline"
                    class="text-destructive hover:text-destructive"
                    :disabled="pending !== null"
                    data-test="delete-history"
                    @click="askDelete"
                >
                    {{ $t('Delete history') }}
                </Button>
                <template v-else>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="pending !== null"
                        data-test="state"
                        @click="setEnabled(!extension.enabled)"
                    >
                        <Spinner v-if="busy('state')" />
                        {{ $t(extension.enabled ? 'Disable' : 'Enable') }}
                    </Button>
                    <Button
                        v-if="extension.previous"
                        type="button"
                        variant="outline"
                        :disabled="
                            pending !== null ||
                            extension.previous.problems.length > 0
                        "
                        :aria-describedby="
                            extension.previous.problems.length > 0
                                ? 'previous-problems'
                                : undefined
                        "
                        data-test="rollback"
                        @click="askRollback"
                    >
                        <Spinner v-if="busy('rollback')" />
                        {{
                            $t('Go back to version :version', {
                                version: extension.previous.version,
                            })
                        }}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        class="text-destructive hover:text-destructive"
                        :disabled="pending !== null"
                        data-test="uninstall"
                        @click="askUninstall"
                    >
                        <Spinner v-if="busy('uninstall')" />
                        {{ $t('Uninstall') }}
                    </Button>
                </template>
            </div>
        </section>

        <ExtensionDeviceForm
            v-if="adding && form"
            :extension="extension.key"
            :options="form"
            :certificate="certificate"
            @close="adding = false"
        />
        <ConfirmDialog
            v-if="extension.previous"
            v-model:open="goingBack"
            title="Go back to the previous version"
            :description="
                $t(
                    'Go back to version :version of :name? The devices and their history stay. Version :current is deleted from the panel and can be installed again.',
                    {
                        version: extension.previous.version,
                        name: extension.name,
                        current: extension.version ?? '',
                    },
                ) +
                (extension.previous.unencrypted
                    ? ' ' +
                      $t(
                          'That version connects without encryption. The saved sign-ins of the devices are deleted and the devices are switched off until you enter them again.',
                      )
                    : '')
            "
            confirm-label="Go back"
            destructive
            @confirm="goBack"
        />
        <ConfirmDialog
            v-model:open="uninstalling"
            title="Uninstall extension"
            :description="
                $t(
                    'Uninstall :name? Its files and the saved sign-ins of its devices are deleted from the panel. The devices and what was read are kept until you delete them. Nothing is changed on any device.',
                    { name: extension.name },
                )
            "
            confirm-label="Uninstall"
            destructive
            @confirm="uninstall"
        />
        <FormDialog
            v-model:open="deleting"
            title="Delete history"
            description="Every device of this extension and everything read from it is deleted for good. Nothing is changed on any device."
            :processing="busy('history')"
            submit-label="Delete history"
            destructive
            :submit-disabled="!canDelete"
            @submit="deleteHistory"
        >
            <FormField
                label="Type the key of the extension to confirm"
                for="confirm-key"
            >
                <code class="text-sm">{{ extension.key }}</code>
                <Input id="confirm-key" v-model="typed" autocomplete="off" />
            </FormField>
        </FormDialog>
    </div>
</template>

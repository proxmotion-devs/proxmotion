<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    deviceStatus,
    overview,
    screenLinks,
    useExtension,
    useFormatters,
    type ExtensionProps,
} from '@proxmotion/theme-sdk';
import ExtensionDeviceForm from '../../../components/admin/ExtensionDeviceForm.vue';
import ExtensionFacts from '../../../components/admin/ExtensionFacts.vue';
import Pagination from '../../../components/admin/Pagination.vue';
import StatusBadge from '../../../components/admin/StatusBadge.vue';

const props = defineProps<ExtensionProps>();
const {
    categories,
    states,
    pending,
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
    <section data-compass="extensions/Show" class="compass-panel grid gap-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="wrap-anywhere">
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
            <button
                v-if="manage && extension.state === 'damaged'"
                type="button"
                :disabled="pending !== null"
                @click="writeAgain"
            >
                {{ $t('Write the files again') }}
            </button>
        </div>

        <p v-if="refusal" role="alert" class="wrap-anywhere text-destructive">
            {{ refusal }}
        </p>
        <p
            v-if="extension.problem"
            role="alert"
            class="wrap-anywhere"
            :class="
                ['damaged', 'untrusted'].includes(extension.state)
                    ? 'text-status-danger-text'
                    : 'text-status-warning-text'
            "
        >
            {{ $t(extension.problem.key, extension.problem.params) }}
        </p>
        <p v-if="extension.state === 'uninstalled'">
            {{
                $t(
                    'The extension is uninstalled. Its devices are kept without their sign-ins, and so is what was read. Install it again to go on.',
                )
            }}
        </p>
        <p v-else-if="!extension.enabled">
            {{
                hasDevices
                    ? $t('The extension is disabled: its devices are not read.')
                    : $t('The extension is disabled.')
            }}
        </p>

        <nav
            v-if="modulePages.length"
            class="flex flex-wrap gap-3"
            :aria-label="$t('Pages')"
        >
            <Link
                v-for="item in modulePages"
                :key="item.href"
                :href="item.href"
                >{{ item.title }}</Link
            >
        </nav>

        <section
            v-if="hasDevices"
            class="grid min-w-0 gap-3"
            :aria-label="$t('Devices')"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="font-medium">{{ $t('Devices') }}</h2>
                <button
                    v-if="form && !adding"
                    type="button"
                    data-test="add-device"
                    @click="add"
                >
                    {{ $t('Add device') }}
                </button>
            </div>
            <ExtensionDeviceForm
                v-if="adding && form"
                :extension="extension.key"
                :options="form"
                :certificate="certificate"
                @close="adding = false"
            />
            <p v-if="devices.data.length === 0" role="status">
                {{ $t('No device yet.') }}
            </p>
            <div v-else class="divide-y rounded-lg border">
                <article
                    v-for="device in devices.data"
                    :key="device.uuid"
                    class="grid min-w-0 gap-1 p-4"
                >
                    <h3
                        class="flex flex-wrap items-center gap-2 font-medium wrap-anywhere"
                    >
                        <Link
                            :href="
                                screenLinks.extensionDevice(
                                    extension.key,
                                    device.uuid,
                                )
                            "
                            class="rounded-sm underline-offset-4 outline-none hover:underline focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            >{{ device.name }}</Link
                        >
                        <StatusBadge
                            v-if="device.read_at"
                            :tone="healthTone[device.health]"
                            :label="healthLabel[device.health]"
                        />
                        <StatusBadge v-bind="deviceStatus(device)" /><Link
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
                    </h3>
                    <p class="text-sm wrap-anywhere text-muted-foreground">
                        <span class="font-mono"
                            >{{ device.host }}:{{ device.port }}</span
                        >
                        <template v-if="device.node">
                            · {{ device.node.name }}</template
                        >
                        <template v-else-if="device.location">
                            · {{ device.location.name }}</template
                        >
                    </p>
                    <p
                        v-if="device.error"
                        class="text-sm wrap-anywhere text-status-danger-text"
                    >
                        {{ device.error }}
                    </p>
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
                </article>
            </div>
            <Pagination :paginator="devices" />
        </section>

        <details v-if="extension.details" class="min-w-0 rounded-lg border p-4">
            <summary
                class="cursor-pointer rounded-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
            >
                <h2 class="inline font-medium">{{ $t('Details') }}</h2>
            </summary>
            <div class="mt-3 grid min-w-0 gap-3">
                <p class="wrap-anywhere">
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
            <h2 class="font-medium">{{ $t('Manage extension') }}</h2>
            <p
                v-if="extension.previous?.problems.length"
                id="previous-problems"
                class="text-sm text-status-warning-text"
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
            </p>
            <div
                v-if="extension.state === 'uninstalled'"
                class="grid justify-items-start gap-2"
            >
                <button
                    v-if="!deleting"
                    type="button"
                    :disabled="pending !== null"
                    data-test="delete-history"
                    @click="askDelete"
                >
                    {{ $t('Delete history') }}
                </button>
                <form
                    v-else
                    class="grid min-w-0 gap-2"
                    @submit.prevent="deleteHistory"
                >
                    <p role="alert">
                        {{
                            $t(
                                'Every device of this extension and everything read from it is deleted for good. Nothing is changed on any device.',
                            )
                        }}
                    </p>
                    <label class="grid min-w-0 gap-1">
                        {{ $t('Type the key of the extension to confirm') }}
                        <code class="wrap-anywhere">{{ extension.key }}</code>
                        <input
                            v-model="typed"
                            autocomplete="off"
                            class="rounded-md border px-3 py-1.5"
                        />
                    </label>
                    <div class="flex flex-wrap gap-2">
                        <button
                            type="submit"
                            :disabled="!canDelete || pending !== null"
                        >
                            {{ $t('Delete history') }}
                        </button>
                        <button type="button" @click="deleting = false">
                            {{ $t('Cancel') }}
                        </button>
                    </div>
                </form>
            </div>
            <div v-else-if="goingBack && extension.previous" class="grid gap-2">
                <p role="alert">
                    {{
                        $t(
                            'Go back to version :version of :name? The devices and their history stay. Version :current is deleted from the panel and can be installed again.',
                            {
                                version: extension.previous.version,
                                name: extension.name,
                                current: extension.version ?? '',
                            },
                        )
                    }}
                    <template v-if="extension.previous.unencrypted">
                        {{
                            $t(
                                'That version connects without encryption. The saved sign-ins of the devices are deleted and the devices are switched off until you enter them again.',
                            )
                        }}
                    </template>
                </p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" @click="goBack">
                        {{ $t('Go back') }}
                    </button>
                    <button type="button" @click="goingBack = false">
                        {{ $t('Cancel') }}
                    </button>
                </div>
            </div>
            <div v-else-if="uninstalling" class="grid gap-2">
                <p role="alert">
                    {{
                        $t(
                            'Uninstall :name? Its files and the saved sign-ins of its devices are deleted from the panel. The devices and what was read are kept until you delete them. Nothing is changed on any device.',
                            { name: extension.name },
                        )
                    }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" @click="uninstall">
                        {{ $t('Uninstall') }}
                    </button>
                    <button type="button" @click="uninstalling = false">
                        {{ $t('Cancel') }}
                    </button>
                </div>
            </div>
            <div v-else class="flex flex-wrap gap-2">
                <button
                    type="button"
                    :disabled="pending !== null"
                    data-test="state"
                    @click="setEnabled(!extension.enabled)"
                >
                    {{ $t(extension.enabled ? 'Disable' : 'Enable') }}
                </button>
                <button
                    v-if="extension.previous"
                    type="button"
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
                    {{
                        $t('Go back to version :version', {
                            version: extension.previous.version,
                        })
                    }}
                </button>
                <button
                    type="button"
                    :disabled="pending !== null"
                    data-test="uninstall"
                    @click="askUninstall"
                >
                    {{ $t('Uninstall') }}
                </button>
            </div>
        </section>
    </section>
</template>

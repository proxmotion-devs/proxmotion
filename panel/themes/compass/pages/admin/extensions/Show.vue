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
        <h1 class="flex flex-wrap items-center gap-2 wrap-anywhere">
            {{ extension.name }} {{ extension.version }}
            <StatusBadge
                :tone="states[extension.state].tone"
                :label="states[extension.state].label"
            />
        </h1>
        <p v-if="refusal" role="alert" class="wrap-anywhere text-destructive">
            {{ refusal }}
        </p>
        <p
            v-if="manage && extension.previous?.problems.length"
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
        </p>
        <p v-if="extension.problem" role="alert">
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
            {{ $t('The extension is disabled: its devices are not read.') }}
        </p>
        <template v-if="extension.details">
            <p class="wrap-anywhere">
                {{ extension.details.publisher }} ·
                {{ $t(categories[extension.details.category]) }}
            </p>
            <p class="wrap-anywhere">{{ extension.details.description }}</p>
            <details>
                <summary>{{ $t('Details') }}</summary>
                <ExtensionFacts class="mt-3" :details="extension.details" />
            </details>
        </template>

        <template v-if="manage">
            <div
                v-if="extension.state === 'uninstalled'"
                class="grid justify-items-start gap-2"
            >
                <button
                    v-if="!deleting"
                    type="button"
                    :disabled="pending !== null"
                    @click="askDelete"
                >
                    {{ $t('Delete history') }}
                </button>
                <form v-else class="grid gap-2" @submit.prevent="deleteHistory">
                    <p role="alert">
                        {{
                            $t(
                                'Every device of this extension and everything read from it is deleted for good. Nothing is changed on any device.',
                            )
                        }}
                    </p>
                    <label class="grid gap-1">
                        {{ $t('Type the key of the extension to confirm') }}
                        <code>{{ extension.key }}</code>
                        <input v-model="typed" autocomplete="off" />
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
                    v-if="extension.state === 'damaged'"
                    type="button"
                    :disabled="pending !== null"
                    @click="writeAgain"
                >
                    {{ $t('Write the files again') }}
                </button>
                <button
                    type="button"
                    :disabled="pending !== null"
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
                    @click="askUninstall"
                >
                    {{ $t('Uninstall') }}
                </button>
            </div>
        </template>

        <h2>{{ $t('Devices') }}</h2>
        <p v-if="devices.data.length === 0" role="status">
            {{ $t('No device yet.') }}
        </p>
        <article
            v-for="device in devices.data"
            :key="device.uuid"
            class="grid gap-1 border-t pt-3"
        >
            <h3 class="flex flex-wrap items-center gap-2 wrap-anywhere">
                <Link
                    :href="
                        screenLinks.extensionDevice(extension.key, device.uuid)
                    "
                    >{{ device.name }}</Link
                >
                <StatusBadge
                    v-if="device.read_at"
                    :tone="healthTone[device.health]"
                    :label="healthLabel[device.health]"
                />
                <StatusBadge v-bind="deviceStatus(device)" />
            </h3>
            <p class="wrap-anywhere">
                {{ device.host }}:{{ device.port }}
                <template v-if="device.node">
                    · {{ device.node.name }}</template
                >
                <template v-else-if="device.location">
                    · {{ device.location.name }}</template
                >
            </p>
            <p v-if="device.error" class="wrap-anywhere text-destructive">
                {{ device.error }}
            </p>
            <p v-if="device.read_at" class="text-sm">
                {{ $t('Read :time', { time: formatDateTime(device.read_at) }) }}
            </p>
        </article>
        <Pagination :paginator="devices" />
        <ExtensionDeviceForm
            v-if="adding && form"
            :extension="extension.key"
            :options="form"
            :certificate="certificate"
            @close="adding = false"
        />
        <button
            v-else-if="form"
            type="button"
            class="justify-self-start"
            @click="add"
        >
            {{ $t('Add device') }}
        </button>
    </section>
</template>

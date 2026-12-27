<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import InternalNotes from '../../../components/InternalNotes.vue';
import VmTaskDetails from '../../../components/servers/VmTaskDetails.vue';
import {
    useServerAccess,
    useContainerDetails,
    useServerRetry,
    useServerPower,
    useContainerReinstall,
    useServerConfirmation,
    useServerTaskHistory,
    useServerFailure,
    useServerTaskAnnouncements,
    useFormatters,
    useLocale,
    type ContainerDetailsProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ContainerDetailsProps>();
const { t } = useLocale();
const { formatMib } = useFormatters();
const { tab, tabs, notice, blocked, elsewhere, busy, power, vmState } =
    useContainerDetails(props);
const {
    consoleUrl,
    recoveryUrl,
    revealing,
    revealPassword,
    revealedPassword,
    hidePassword,
    passwordFailed,
} = useServerAccess(props, tab);
const {
    options,
    choose,
    confirm,
    cancel,
    pending,
    processing,
    error,
    available,
} = useServerPower(() => ({
    server: props.server,
    power: power.value,
    vm: props.live?.vm,
    busy: blocked.value,
}));
const { retryServer, pending: retrying } = useServerRetry({
    get server() {
        return props.server.uuid;
    },
    get canRetry() {
        return props.server.can_retry && !busy.value;
    },
});
const { headline } = useServerFailure(props);
const announcement = useServerTaskAnnouncements(props);
const { TASK_TYPE_LABELS, TASK_STATUS_LABELS, stepRows, stepLabel, stepState } =
    useServerTaskHistory(props);
const canReinstall = computed(
    () =>
        props.server.status === 'active' &&
        !!props.server.archive &&
        !props.server.billing_system,
);
const reinstall = useContainerReinstall({
    get server() {
        return props.server.uuid;
    },
    get hostname() {
        return props.server.hostname;
    },
    get templates() {
        return props.containerTemplates;
    },
    get disabled() {
        return blocked.value || !canReinstall.value;
    },
});
const canDelete = computed(
    () => props.server.can_terminate && !busy.value && !elsewhere.value,
);
const warning =
    'The container and its root filesystem are deleted on Proxmox and its IP addresses are released.';
const deletion = useServerConfirmation({
    get server() {
        return props.server.uuid;
    },
    get hostname() {
        return props.server.hostname;
    },
    operation: 'terminate',
    description: warning,
    get nodeLost() {
        return props.server.node_lost;
    },
    get disabled() {
        return !canDelete.value;
    },
});
watch([tab, () => props.server.uuid], () => {
    reinstall.open.value = false;
    deletion.cancel();
    cancel();
});
</script>
<template>
    <Head :title="server.hostname" />
    <main class="compass-panel space-y-5">
        <header>
            <p>
                LXC · {{ server.vmid }} · {{ server.cluster }} /
                {{ server.node }}
            </p>
            <h1>{{ server.hostname }}</h1>
        </header>
        <p role="status" aria-live="polite">{{ announcement }}</p>
        <p v-if="notice" role="alert">{{ t(notice.label, notice.params) }}</p>
        <p v-if="server.can_retry">
            {{ headline }}
            <button :disabled="busy || !!retrying" @click="retryServer">
                {{ t('Retry') }}
            </button>
        </p>
        <nav class="flex gap-3" :aria-label="t('Server sections')">
            <button
                v-for="item in tabs"
                :key="item.value"
                :aria-pressed="tab === item.value"
                @click="tab = item.value"
            >
                {{ t(item.label) }}
            </button>
        </nav>
        <section v-if="tab === 'tasks'" class="space-y-3">
            <article v-for="task in tasks" :key="task.uuid">
                <h2>
                    {{ t(TASK_TYPE_LABELS[task.type]) }} ·
                    {{ t(TASK_STATUS_LABELS[task.status]) }}
                </h2>
                <p>{{ task.error }}</p>
                <VmTaskDetails :task="task" />
                <ol>
                    <li v-for="row in stepRows(task)" :key="row.key">
                        {{ stepLabel(row.key) }} · {{ t(stepState(task, row)) }}
                        {{ row.step?.message }}
                    </li>
                </ol>
            </article>
        </section>
        <InternalNotes
            v-else-if="tab === 'notes' && notes"
            :key="server.uuid + 'notes'"
            subject="server"
            :uuid="server.uuid"
            :notes="notes"
        />
        <template v-else>
            <div class="compass-metrics">
                <div>
                    {{ t('vCPU cores') }}<strong>{{ server.cpu_cores }}</strong>
                </div>
                <div>
                    {{ t('Memory')
                    }}<strong>{{ formatMib(server.memory_mib) }}</strong>
                </div>
                <div>
                    {{ t('Root filesystem allocation')
                    }}<strong>{{ formatMib(server.disk_mib) }}</strong>
                </div>
            </div>
            <p>
                {{ server.location }} · {{ server.storage }} ·
                {{ server.archive }} · {{ server.addresses.join(', ') }}
            </p>
            <section v-if="server.status === 'active'" class="space-y-3">
                <p>{{ vmState }} · {{ power }}</p>
                <div class="flex flex-wrap gap-3">
                    <button
                        v-for="item in options"
                        :key="item.value"
                        :disabled="
                            processing ||
                            !available.some((x) => x.value === item.value)
                        "
                        @click="choose(item.value)"
                    >
                        {{ t(item.label) }}
                    </button>
                    <a
                        v-if="consoleUrl"
                        :href="consoleUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        >{{ t('Open console') }}</a
                    >
                    <a
                        v-if="recoveryUrl"
                        :href="recoveryUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        >{{ t('Recovery console') }}</a
                    >
                </div>
                <div v-if="pending">
                    <p>
                        {{ pending.hostname }} · {{ t(pending.question) }}
                        {{ t(pending.description) }}
                    </p>
                    <button @click="cancel">{{ t('Cancel') }}</button
                    ><button :disabled="processing" @click="confirm">
                        {{ t(pending.label) }}
                    </button>
                </div>
                <p v-if="error" role="alert">{{ error }}</p>
                <div v-if="server.has_password">
                    <template v-if="revealedPassword"
                        ><code>{{ revealedPassword }}</code
                        ><button @click="hidePassword">
                            {{ t('Hide password') }}
                        </button></template
                    >
                    <button
                        v-else
                        :disabled="revealing"
                        @click="revealPassword"
                    >
                        {{ t('Show password') }}
                    </button>
                    <p v-if="passwordFailed" role="alert">
                        {{ t('Could not read the root password.') }}
                    </p>
                </div>
                <button
                    v-if="canReinstall"
                    :disabled="blocked || deletion.open.value"
                    @click="reinstall.openDialog"
                >
                    {{ t('Reinstall') }}
                </button>
                <form
                    v-if="canReinstall && reinstall.open.value"
                    @submit.prevent="reinstall.submit"
                    class="grid gap-3"
                >
                    <p>
                        {{
                            t(
                                'Reinstall wipes the root filesystem and generates a new root password. The container ID and IP addresses are kept.',
                            )
                        }}
                    </p>
                    <label
                        >{{ t('LXC template')
                        }}<select v-model="reinstall.form.lxc_template">
                            <option
                                v-for="item in reinstall.options.value"
                                :key="item.value"
                                :value="item.value"
                            >
                                {{ item.label }}
                            </option>
                        </select></label
                    >
                    <label
                        >{{ t('Hostname') }} · {{ server.hostname
                        }}<input
                            v-model="reinstall.form.confirm_hostname"
                            autocomplete="off"
                    /></label>
                    <p
                        v-for="message in reinstall.form.errors"
                        :key="message"
                        role="alert"
                    >
                        {{ message }}
                    </p>
                    <button type="button" @click="reinstall.open.value = false">
                        {{ t('Cancel') }}
                    </button>
                    <button
                        :disabled="
                            blocked ||
                            !reinstall.matches.value ||
                            reinstall.form.processing
                        "
                    >
                        {{ t('Reinstall') }}
                    </button>
                </form>
            </section>
            <button
                v-if="canDelete"
                :disabled="reinstall.open.value"
                @click="deletion.openDialog"
            >
                {{ t('Delete container') }}
            </button>
            <form
                v-if="deletion.open.value"
                class="grid gap-3"
                @submit.prevent="deletion.confirm"
            >
                <p>{{ t(warning) }}</p>
                <label
                    >{{ t('Hostname') }} · {{ server.hostname
                    }}<input
                        autocomplete="off"
                        v-model="deletion.form.confirm_hostname"
                /></label>
                <p role="alert">
                    {{
                        deletion.form.errors.confirm_hostname ||
                        deletion.error.value
                    }}
                </p>
                <button type="button" @click="deletion.cancel">
                    {{ t('Cancel') }}
                </button>
                <button :disabled="!deletion.canConfirm.value">
                    {{ t('Delete container') }}
                </button>
            </form>
        </template>
    </main>
</template>

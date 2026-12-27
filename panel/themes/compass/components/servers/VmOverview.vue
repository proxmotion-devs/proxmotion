<script setup lang="ts">
import {
    useLocale,
    type ServerDetailsProps,
    type useServerDetails,
} from '@proxmotion/theme-sdk';
const props = defineProps<{
    page: ServerDetailsProps;
    details: ReturnType<typeof useServerDetails>;
}>();
const { t } = useLocale();
const server = props.page.server.uuid;
import { computed, ref } from 'vue';
import VmAddress from './VmAddress.vue';
import {
    useServerActions,
    useServerConfirmation,
    useServerSuspend,
    useServerUnsuspend,
    useServerPasswordReset,
    useServerReinstall,
    useServerReinstallLimit,
    useServerMove,
    useServerMoveHistory,
    useServerDiskMove,
    useServerScripts,
    useServerHostname,
    useServerResources,
    useServerAddresses,
    useServerAntiSpoofing,
    useAntiSpoofingPrompt,
    useReapplyAddresses,
    type ServerConfirmationProps,
} from '@proxmotion/theme-sdk';
const actions = useServerActions(props.page);
const target = {
    server,
    get hostname() {
        return props.page.server.hostname;
    },
    get disabled() {
        return props.details.vmBlocked.value;
    },
};
const active = computed(() => props.details.active.value && !target.disabled);
const host = useServerHostname({
    server,
    get hostname() {
        return target.hostname;
    },
    get platform() {
        return props.page.server.platform;
    },
    get disabled() {
        return !active.value;
    },
});
const resources = useServerResources({
    server,
    get options() {
        return props.page.resourceOptions;
    },
    get disabled() {
        return !active.value;
    },
});
const ips = useServerAddresses({
    server,
    get addresses() {
        return props.page.server.addresses;
    },
    get pools() {
        return props.page.addressPools;
    },
    get refused() {
        return props.page.refusedPools;
    },
    get disabled() {
        return !active.value;
    },
});
const addressSection = ref<HTMLDetailsElement>();
function assignAddress(address: string) {
    if (addressSection.value) addressSection.value.open = true;
    ips.openDialog(address);
}
defineExpose({ assignAddress });
const apply = useReapplyAddresses({
    server,
    get disabled() {
        return !active.value || !props.page.server.addresses.length;
    },
});
const filter = {
    server,
    get addresses() {
        return props.page.server.addresses.map((a) => a.address);
    },
    get disabled() {
        return (
            props.details.busy.value || !props.details.offerAntiSpoofing.value
        );
    },
};
const anti = useServerAntiSpoofing(filter);
const prompt = useAntiSpoofingPrompt({
    get addresses() {
        return filter.addresses;
    },
    get disabled() {
        return filter.disabled;
    },
    submit: anti.submit,
});
const reset = useServerPasswordReset({
    server,
    get disabled() {
        return !active.value || props.details.agentDown.value;
    },
});
const reinstall = useServerReinstall({
    server,
    get hostname() {
        return target.hostname;
    },
    get disabled() {
        return (
            !props.details.active.value ||
            props.details.busy.value ||
            ['moving', 'elsewhere'].includes(props.details.vmState.value)
        );
    },
    get options() {
        return props.page.reinstallOptions;
    },
    get sshKeys() {
        return props.page.sshKeys.keys.map((k) => k.public_key).join('\n');
    },
});
const limit = useServerReinstallLimit({
    server,
    get limit() {
        return props.page.reinstallLimit;
    },
});
const move = useServerMove({
    server,
    get hostname() {
        return target.hostname;
    },
    get options() {
        return props.page.moveOptions;
    },
    get disabled() {
        return target.disabled || !props.details.canMove.value;
    },
});
const disk = useServerDiskMove({
    server,
    get options() {
        return props.page.diskMove;
    },
    get disabled() {
        return target.disabled || !props.details.canMove.value;
    },
});
const moves = useServerMoveHistory({
    server,
    get moves() {
        return props.page.moveOptions.moves;
    },
    get disabled() {
        return props.details.busy.value;
    },
});
const scripts = useServerScripts({
    serverUuid: server,
    get hostname() {
        return target.hostname;
    },
    get disabled() {
        return !active.value || props.details.agentDown.value;
    },
    get scripts() {
        return props.page.scripts;
    },
    get runs() {
        return props.page.scriptRuns;
    },
});
const suspend = useServerSuspend(
    {
        server,
        get paused() {
            return props.page.server.suspends_paused;
        },
        get disabled() {
            return !active.value;
        },
    },
    actions.suspending,
);
const resume = useServerUnsuspend({
    server,
    get disabled() {
        return (
            props.details.busy.value || props.page.server.status !== 'suspended'
        );
    },
});
const operation = ref<ServerConfirmationProps['operation']>('terminate');
const allowed = computed(
    () =>
        !props.details.busy.value &&
        (operation.value === 'rebuild'
            ? props.page.server.can_rebuild
            : operation.value === 'trial-reset'
              ? active.value &&
                props.page.server.is_test &&
                !props.page.server.billing_system
              : !['moving', 'elsewhere'].includes(
                    props.details.vmState.value,
                ) &&
                ['active', 'suspended', 'error'].includes(
                    props.page.server.status,
                )),
);
const warning = computed(() =>
    operation.value === 'terminate'
        ? 'The VM and its disks are deleted on Proxmox and its IP addresses are released. This cannot be undone, also for a server of a billing system.'
        : operation.value === 'trial-reset'
          ? 'The server is rolled back to its trial base snapshot, or reinstalled from its template when it has none. Everything written since is lost and every app installed since is removed. IP addresses and SSH keys stay.'
          : 'The VM this creation left behind and its disks are deleted, then the server is created again from its OS template with the same VMID, IP addresses and MAC address. Use it when Retry keeps failing on a broken VM. A VM Proxmotion did not create for this server is never deleted.',
);
const confirmation = useServerConfirmation({
    server,
    get hostname() {
        return target.hostname;
    },
    get disabled() {
        return !allowed.value;
    },
    get operation() {
        return operation.value;
    },
    get description() {
        return warning.value;
    },
    get nodeLost() {
        return props.page.server.node_lost;
    },
});
function ask(op: ServerConfirmationProps['operation']) {
    operation.value = op;
    confirmation.openDialog();
}
</script>
<template>
    <div class="grid gap-4">
        <a :href="actions.clusterUrl.value"
            >{{ page.server.cluster.name }} / {{ page.server.node }}</a
        >
        <details v-if="details.active.value">
            <summary>{{ t('Resources') }}</summary>
            <p>
                {{ page.server.cpu_cores }} ·
                {{ actions.formatMib(page.server.memory_mib) }}
            </p>
            <button :disabled="!active" @click="resources.openDialog">
                {{ t('Change resources') }}
            </button>
            <form
                v-if="resources.open.value"
                @submit.prevent="resources.submit"
            >
                <select
                    v-model="resources.form.package"
                    :aria-label="t('Package')"
                    @change="resources.choosePackage(resources.form.package)"
                >
                    <option
                        v-for="item in resources.packageOptions.value"
                        :key="item.value"
                        :value="item.value"
                    >
                        {{ item.label }}
                    </option>
                </select>
                <label
                    >{{ t('vCPU cores')
                    }}<input
                        type="number"
                        min="1"
                        v-model.number="resources.form.cpu_cores"
                /></label>
                <label
                    >{{ t('Memory')
                    }}<input
                        type="number"
                        min="1"
                        v-model.number="resources.form.memory_mib"
                /></label>
                <label
                    >{{ t('Disk (GiB)')
                    }}<input
                        type="number"
                        min="1"
                        v-model.number="resources.form.disk_gib"
                /></label>
                <p v-if="resources.smallerDisk.value">
                    {{
                        t(
                            'Disks cannot shrink: the disk keeps its current size.',
                        )
                    }}
                </p>
                <button :disabled="!active">{{ t('Save') }}</button
                >{{ Object.values(resources.form.errors).join(' ') }}
            </form>
            <button :disabled="!active" @click="host.openDialog">
                {{ t('Hostname') }}
            </button>
            <form v-if="host.open.value" @submit.prevent="host.submit">
                <input
                    v-model="host.form.hostname"
                    :aria-label="t('Hostname')"
                /><button>{{ t('Save') }}</button
                >{{ host.form.errors.hostname }}
            </form>
        </details>
        <details ref="addressSection" :open="!page.server.addresses.length">
            <summary>{{ t('IP addresses') }}</summary>
            <p v-if="!page.server.addresses.length" role="alert">
                {{
                    t(
                        'Without an address the network inside the server does not work, and the firewall lets none of its traffic through. Add one from a pool of the location.',
                    )
                }}
            </p>
            <p v-if="details.applyingAddresses.value" role="status">
                {{
                    t(
                        'The addresses are being applied: firewall first, then inside the server. The task list shows each step.',
                    )
                }}
            </p>
            <p v-for="pool in page.refusedPools" :key="pool.label">
                {{ pool.label }}: {{ pool.reason }}
            </p>
            <p v-if="ips.blockedReason.value">
                {{ t(ips.blockedReason.value) }}
            </p>
            <VmAddress
                v-for="item in page.server.addresses"
                :key="item.address"
                :item="item"
                :server="server"
                :disabled="!active"
                :rdns="details.canEditRdns(item)"
            />
            <button
                v-if="active && ips.canAdd.value"
                @click="
                    ips.openDialog();
                    if (!ips.rows.value.length) ips.addRow();
                "
            >
                {{ t('Add') }}
            </button>
            <form v-if="ips.open.value" @submit.prevent="ips.submit">
                <p v-if="page.server.firewall_note" role="alert">
                    {{ page.server.firewall_note }}
                </p>
                <template v-for="row in ips.rows.value" :key="row.id"
                    ><select v-model="row.pool" :aria-label="t('IP pool')">
                        <option
                            v-for="item in ips.poolOptions(row.ip_version)"
                            :key="item.value"
                            :value="item.value"
                        >
                            {{ item.label }}
                        </option>
                    </select>
                    <input
                        v-if="row.specific"
                        v-model="row.address"
                        :aria-label="t('Address')"
                        required
                /></template>
                <p>{{ t('After this change') }}</p>
                <ul>
                    <li v-for="item in ips.preview.value" :key="item.key">
                        <code>{{ item.label }}</code>
                        <template v-if="item.primary"
                            >· {{ t('Primary') }}</template
                        >
                        <template v-if="item.state === 'added'"
                            >· {{ t('Added') }}</template
                        >
                    </li>
                </ul>
                <button :disabled="!active">{{ t('Save') }}</button
                >{{ Object.values(ips.errors.value).join(' ') }}
            </form>
            <button
                v-if="
                    !apply.open.value && active && page.server.addresses.length
                "
                @click="apply.open.value = true"
            >
                {{ t('Reapply addresses') }}
            </button>
            <template v-if="apply.open.value"
                ><button @click="apply.open.value = false">
                    {{ t('Cancel') }}</button
                ><button
                    :disabled="apply.processing.value"
                    @click="apply.confirm"
                >
                    {{ t('Reapply addresses') }} · {{ target.hostname }}
                </button></template
            >
            <button
                v-if="!filter.disabled && !prompt.open.value"
                @click="prompt.open.value = true"
            >
                {{ t('Enable anti-spoofing') }}
            </button>
            <template v-if="prompt.open.value"
                ><p>{{ filter.addresses.join(', ') }}</p>
                <button @click="prompt.open.value = false">
                    {{ t('Cancel') }}</button
                ><button @click="prompt.confirm">
                    {{ t('Enable anti-spoofing') }}
                </button></template
            >
        </details>
        <details v-if="details.canMove.value">
            <summary>{{ t('Move') }}</summary>
            <p v-for="item in page.moveOptions.moves" :key="item.uuid">
                {{ item.from }} → {{ item.to }} ·
                {{ t(moves.statusLabels[item.status]) }}
                <button
                    v-if="item.can_finish"
                    :disabled="details.busy.value"
                    @click="moves.finishMove(item)"
                >
                    {{ t('Finish move') }}
                </button>
            </p>
            <button
                :disabled="!!page.moveOptions.refusal || target.disabled"
                @click="move.openDialog"
            >
                {{ t('Move') }}</button
            >{{ page.moveOptions.refusal }}
            <form v-if="move.open.value" @submit.prevent="move.submit">
                <select
                    v-model="move.form.node"
                    :aria-label="t('Node')"
                    required
                >
                    <option
                        v-for="node in move.nodeOptions.value"
                        :key="node.value"
                        :value="node.value"
                        :disabled="node.disabled"
                    >
                        {{ node.label }}
                    </option>
                </select>
                <label v-if="page.moveOptions.routed"
                    ><input
                        type="checkbox"
                        required
                        v-model="move.form.routed_confirmed"
                    />{{
                        t(
                            'The provider routes the addresses of this server to the new node (the panel cannot move a route).',
                        )
                    }}</label
                >
                <label v-if="move.needsHostname.value"
                    >{{ target.hostname
                    }}<input v-model="move.form.confirm_hostname" /></label
                ><button>{{ t('Move') }}</button
                >{{ Object.values(move.form.errors).join(' ') }}
            </form>
            <button
                :disabled="target.disabled || !!page.diskMove.unavailable"
                @click="disk.show"
            >
                {{ t('Move disk') }}
            </button>
            <form v-if="disk.open.value" @submit.prevent="disk.submit">
                <select v-model="disk.form.storage" :aria-label="t('Storage')">
                    <option
                        v-for="item in disk.storageOptions.value"
                        :key="item.value"
                        :value="item.value"
                        :disabled="item.disabled"
                    >
                        {{ item.label }}
                    </option></select
                ><button>{{ t('Move disk') }}</button
                >{{ disk.form.errors.storage }}
            </form>
        </details>
        <details>
            <summary>{{ t('Access') }}</summary>
            <button
                v-if="active && !details.agentDown.value"
                @click="reset.open.value = true"
            >
                {{ t('Reset root password') }}
            </button>
            <template v-if="reset.open.value"
                ><button @click="reset.open.value = false">
                    {{ t('Cancel') }}</button
                ><button @click="reset.confirm">
                    {{ t('Reset root password') }} · {{ target.hostname }}
                </button></template
            >
            <template v-if="page.scripts.length"
                ><select
                    v-model="scripts.chosen.value"
                    :aria-label="t('Scripts')"
                >
                    <option
                        v-for="item in scripts.options.value"
                        :key="item.value"
                        :value="item.value"
                    >
                        {{ item.label }}
                    </option>
                </select>
                <button
                    :disabled="!active || details.agentDown.value"
                    @click="scripts.open.value = true"
                >
                    {{ t('Run script') }}</button
                ><template v-if="scripts.open.value"
                    ><button @click="scripts.open.value = false">
                        {{ t('Cancel') }}</button
                    ><button @click="scripts.confirm">
                        {{ scripts.chosenName.value }} · {{ target.hostname }}
                    </button></template
                ></template
            >
            <p v-if="details.hasReinstallLimit.value">
                {{ limit.summary.value }}
            </p>
            <button
                v-if="details.active.value"
                :disabled="details.busy.value"
                @click="reinstall.open.value = true"
            >
                {{ t('Reinstall') }}
            </button>
            <form
                v-if="reinstall.open.value"
                @submit.prevent="reinstall.submit"
            >
                <p>
                    {{
                        t(
                            'Its snapshots are deleted and its apps removed; its backups are kept.',
                        )
                    }}
                    · {{ target.hostname }} ·
                    {{
                        t(
                            'All data on the server is deleted and the chosen operating system is installed. IP addresses and resources stay the same. A new root password is created.',
                        )
                    }}
                </p>
                <select
                    v-model="reinstall.form.os_template"
                    :aria-label="t('OS template')"
                >
                    <option
                        v-for="item in reinstall.templateOptions.value"
                        :key="item.value"
                        :value="item.value"
                    >
                        {{ item.label }}
                    </option></select
                ><label
                    >{{ target.hostname
                    }}<input
                        v-model="reinstall.form.confirm_hostname"
                        autocomplete="off" /></label
                ><button type="button" @click="reinstall.open.value = false">
                    {{ t('Cancel') }}</button
                ><button>{{ t('Reinstall') }}</button
                >{{ Object.values(reinstall.form.errors).join(' ') }}
            </form>
        </details>
        <section class="flex flex-wrap gap-3">
            <button v-if="active" @click="suspend.openDialog">
                {{ t('Suspend') }}
            </button>
            <form
                v-if="actions.suspending.value"
                @submit.prevent="suspend.submit"
            >
                {{ t(suspend.description.value)
                }}<input
                    v-model="suspend.form.reason"
                    :aria-label="t('Reason')"
                /><button>{{ t('Suspend') }}</button>
            </form>
            <button
                v-if="page.server.status === 'suspended'"
                :disabled="details.busy.value"
                @click="resume.open.value = true"
            >
                {{ t('Unsuspend') }}
            </button>
            <template v-if="resume.open.value"
                ><button @click="resume.open.value = false">
                    {{ t('Cancel') }}</button
                ><button @click="resume.submit">
                    {{ t('Unsuspend') }} · {{ target.hostname }}
                </button></template
            >
            <template v-if="!confirmation.open.value && !details.busy.value">
                <button v-if="page.server.can_rebuild" @click="ask('rebuild')">
                    {{ t('Rebuild from scratch') }}
                </button>
                <button
                    v-if="
                        page.server.is_test &&
                        active &&
                        !page.server.billing_system
                    "
                    @click="ask('trial-reset')"
                >
                    {{ t('Reset after trial') }}
                </button>
                <button
                    v-if="
                        !['moving', 'elsewhere'].includes(
                            details.vmState.value,
                        ) &&
                        ['active', 'suspended', 'error'].includes(
                            page.server.status,
                        )
                    "
                    @click="ask('terminate')"
                >
                    {{ t('Delete server') }}
                </button>
            </template>
            <form
                v-if="confirmation.open.value"
                @submit.prevent="confirmation.confirm"
            >
                <p>{{ t(warning) }}</p>
                <label v-if="confirmation.canWriteOff.value"
                    ><input
                        type="checkbox"
                        v-model="confirmation.form.node_gone"
                    />{{
                        t(
                            'It is gone for good: delete the server from the panel only',
                        )
                    }}
                    ·
                    {{
                        t(
                            'Its node cannot be reached. Tick this only if the machine will never run again: its IP addresses become free for other servers, and backups on it are lost.',
                        )
                    }}</label
                >
                <label
                    >{{ target.hostname
                    }}<input
                        autocomplete="off"
                        v-model="confirmation.form.confirm_hostname" /></label
                ><button type="button" @click="confirmation.cancel">
                    {{ t('Cancel') }}</button
                ><button :disabled="!confirmation.canConfirm.value">
                    {{ t('Confirm') }}
                </button>
                <p role="alert">
                    {{
                        confirmation.error.value ||
                        confirmation.form.errors.confirm_hostname
                    }}
                </p>
            </form>
        </section>
    </div>
</template>

<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Download, Plus, Search } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import ServerStatusBadge from '@/components/admin/ServerStatusBadge.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Pagination from '@/components/admin/Pagination.vue';
import Heading from '@/components/Heading.vue';
import ServerPowerState from '@/components/servers/ServerPowerState.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { create as createBatch } from '@/routes/admin/server-batches';
import {
    adopt,
    bulkTerminate,
    create,
    index,
    show,
} from '@/routes/admin/servers';
import type { Paginated, ServerListItem, ServerStatus } from '@/types/admin';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Servers', href: index() }] },
});

const props = defineProps<{
    servers: Paginated<ServerListItem>;
    showTerminated: boolean;
    /** Only servers with this status, e.g. the suspended ones. */
    status: ServerStatus | null;
    /** Text the list is searched for (hostname, IP address, billing ID, VMID). */
    search: string;
    /** Deferred: what Proxmox reports per server uuid; null when its cluster did not answer. */
    power?: Record<string, string | null>;
}>();

// Deleted servers have no VM to ask about; undefined shows nothing while loading.
const powerOf = (server: ServerListItem) =>
    server.status === 'terminated' || props.power === undefined
        ? undefined
        : (props.power[server.uuid] ?? null);

const statusOptions = computed(() =>
    (
        [
            { value: '', label: 'All statuses' },
            { value: 'active', label: 'Active' },
            { value: 'suspended', label: 'Suspended' },
            { value: 'error', label: 'Error' },
            { value: 'pending', label: 'Pending' },
            { value: 'provisioning', label: 'Provisioning' },
            { value: 'reinstalling', label: 'Reinstalling' },
            { value: 'terminating', label: 'Deleting' },
            { value: 'terminated', label: 'Deleted' },
        ] satisfies { value: ServerStatus | ''; label: string }[]
    ).map((option) => ({ ...option, label: trans(option.label) })),
);

// A chosen status lists only its servers; "Show deleted servers" applies to all statuses.
const searchText = ref(props.search);

type TerminationResult = {
    uuid: string;
    hostname: string | null;
    task: string | null;
    reason: string | null;
};

const eligible = computed(() =>
    props.servers.data.filter((server) => server.can_terminate),
);
const selected = ref<string[]>([]);
const targets = ref<ServerListItem[]>([]);
const confirming = ref(false);
const results = ref<TerminationResult[]>([]);
const termination = useForm({ servers: [] as string[], confirmation: '' });
const phrase = computed(() => trans('I CONFIRM'));
const selectionState = computed(() =>
    selected.value.length === 0
        ? false
        : selected.value.length === eligible.value.length || 'indeterminate',
);

watch(
    [
        () => props.servers.current_page,
        () => props.search,
        () => props.status,
        () => props.showTerminated,
    ],
    () => {
        selected.value = [];
        confirming.value = false;
        results.value = [];
    },
);
watch(eligible, (servers) => {
    selected.value = selected.value.filter((uuid) =>
        servers.some((server) => server.uuid === uuid),
    );
});

const toggleServer = (uuid: string, checked: boolean | 'indeterminate') => {
    selected.value =
        checked === true
            ? [...new Set([...selected.value, uuid])]
            : selected.value.filter((selectedUuid) => selectedUuid !== uuid);
};

const confirmTermination = () => {
    targets.value = eligible.value.filter((server) =>
        selected.value.includes(server.uuid),
    );
    termination.clearErrors();
    termination.confirmation = '';
    termination.servers = targets.value.map((server) => server.uuid);
    confirming.value = true;
};

const queueTermination = () => {
    if (
        termination.processing ||
        termination.confirmation.trim() !== phrase.value
    ) {
        return;
    }

    termination.submit(bulkTerminate(), {
        preserveScroll: true,
        onSuccess: (page) => {
            results.value = (page.flash.bulkTermination ??
                []) as TerminationResult[];
            confirming.value = false;
            selected.value = [];
        },
    });
};

const visit = (
    status: ServerStatus | null,
    terminated: boolean,
    search: string = props.search,
) => {
    const query: Record<string, string | number> = {};

    if (search.trim() !== '') {
        query.search = search.trim();
    }

    if (status) {
        query.status = status;
    } else if (terminated) {
        query.terminated = 1;
    }

    router.visit(index({ query }), { preserveScroll: true });
};

const statusFilter = computed({
    get: (): ServerStatus | '' => props.status ?? '',
    set: (value: ServerStatus | '') =>
        visit(value === '' ? null : value, props.showTerminated),
});

const toggleTerminated = (value: boolean | 'indeterminate') =>
    visit(null, value === true);

const runSearch = () =>
    visit(props.status, props.showTerminated, searchText.value);
</script>

<template>
    <Head title="Servers" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Servers"
                description="Virtual servers managed by the panel."
            />
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" as-child>
                    <Link :href="createBatch()">{{
                        $t('Bulk create servers')
                    }}</Link>
                </Button>
                <Button variant="outline" as-child>
                    <Link :href="adopt()">
                        <Download class="h-4 w-4" />
                        {{ $t('Adopt existing VM') }}
                    </Link>
                </Button>
                <Button as-child>
                    <Link :href="create()">
                        <Plus class="h-4 w-4" />
                        {{ $t('Create server') }}
                    </Link>
                </Button>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-4">
            <form
                class="flex w-full gap-2 sm:w-auto"
                role="search"
                data-test="server-search"
                @submit.prevent="runSearch"
            >
                <Input
                    v-model="searchText"
                    type="search"
                    class="min-w-0 flex-1 sm:w-96 sm:flex-none"
                    :placeholder="
                        $t('Hostname, IP address, billing ID or VMID')
                    "
                    :aria-label="$t('Search servers')"
                />
                <Button
                    type="submit"
                    variant="outline"
                    size="icon"
                    :aria-label="$t('Search')"
                >
                    <Search class="h-4 w-4" />
                </Button>
            </form>
            <NativeSelect
                v-model="statusFilter"
                :options="statusOptions"
                class="w-48"
                :aria-label="$t('Status')"
                data-test="status-filter"
            />
            <!-- A chosen status already says which servers are listed. -->
            <Label
                v-if="!status"
                class="flex min-h-9 items-center gap-2 font-normal"
            >
                <Checkbox
                    :model-value="showTerminated"
                    @update:model-value="toggleTerminated"
                />
                {{ $t('Show deleted servers') }}
            </Label>
        </div>

        <div v-if="eligible.length" class="flex flex-wrap items-center gap-4">
            <Label class="flex min-h-9 items-center gap-2 font-normal">
                <Checkbox
                    :model-value="selectionState"
                    @update:model-value="
                        selected =
                            $event === true
                                ? eligible.map((server) => server.uuid)
                                : []
                    "
                />
                {{ $t('Select eligible servers on this page') }}
            </Label>
            <Button
                v-if="selected.length"
                variant="destructive"
                @click="confirmTermination"
            >
                {{
                    $t('Delete selected servers (:count)', {
                        count: String(selected.length),
                    })
                }}
            </Button>
        </div>

        <section
            v-if="results.length"
            class="space-y-2 rounded-xl border p-4"
            aria-live="polite"
        >
            <h2 class="font-medium">{{ $t('Bulk deletion results') }}</h2>
            <ul class="space-y-1 text-sm">
                <li
                    v-for="result in results"
                    :key="result.uuid"
                    class="flex flex-wrap gap-x-2"
                >
                    <span>{{ result.hostname ?? result.uuid }}</span>
                    <Link
                        v-if="result.task"
                        :href="show(result.uuid, { query: { tab: 'tasks' } })"
                        class="underline"
                    >
                        {{ $t('Queued for deletion · View tasks') }}
                    </Link>
                    <span v-else class="text-muted-foreground">{{
                        result.reason
                    }}</span>
                </li>
            </ul>
        </section>

        <FormDialog
            v-model:open="confirming"
            title="Delete selected servers?"
            description="This permanently deletes the selected VMs and their disks. Backups follow the panel retention setting."
            submit-label="Queue deletion"
            :processing="termination.processing"
            :submit-disabled="termination.confirmation.trim() !== phrase"
            destructive
            @submit="queueTermination"
        >
            <ul
                class="max-h-60 divide-y overflow-auto rounded-md border text-sm"
            >
                <li
                    v-for="server in targets"
                    :key="server.uuid"
                    class="px-3 py-2"
                >
                    <div class="font-medium break-all">
                        {{ server.hostname }}
                    </div>
                    <div class="text-muted-foreground">
                        {{ server.location }} · {{ server.node }} · VMID
                        {{ server.vmid }}
                        <span
                            v-if="server.guest_type === 'lxc'"
                            class="ml-1 text-xs text-muted-foreground"
                            >LXC</span
                        >
                        <template v-if="server.billing_system">
                            · {{ server.billing_system }}
                            {{ server.external_id }}
                        </template>
                    </div>
                </li>
            </ul>
            <div class="grid gap-2">
                <Label for="bulk-termination-confirmation">{{
                    $t('Type :phrase to confirm.', { phrase })
                }}</Label>
                <Input
                    id="bulk-termination-confirmation"
                    v-model="termination.confirmation"
                    autocomplete="off"
                />
                <p
                    v-for="(error, field) in termination.errors"
                    :key="field"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    {{ error }}
                </p>
            </div>
        </FormDialog>

        <!--
            Until the content area is wide enough for six columns (64rem, so it
            depends on the sidebar too), one tappable row per server with what a
            ticket names first; the table would only squeeze hostnames apart.
        -->
        <div class="@container">
            <ul
                class="flex flex-col divide-y rounded-xl border text-sm @5xl:hidden"
                data-test="server-rows"
            >
                <li
                    v-for="server in servers.data"
                    :key="server.uuid"
                    class="flex items-center"
                >
                    <Checkbox
                        v-if="server.can_terminate"
                        class="ml-4"
                        :aria-label="
                            $t('Select server :name', { name: server.hostname })
                        "
                        :model-value="selected.includes(server.uuid)"
                        @update:model-value="toggleServer(server.uuid, $event)"
                    />
                    <Link
                        :href="show(server.uuid)"
                        class="flex min-w-0 flex-1 flex-col gap-1 px-4 py-3 outline-none hover:bg-muted/30 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:ring-inset"
                    >
                        <span
                            class="flex flex-wrap items-center gap-x-2 gap-y-1"
                        >
                            <span class="min-w-0 font-medium break-all">{{
                                server.vm_name ?? server.hostname
                            }}</span>
                            <ServerStatusBadge :status="server.status" />
                            <StatusBadge
                                v-if="server.unprotected"
                                tone="warning"
                                label="Anti-spoofing off"
                            />
                            <ServerPowerState :power="powerOf(server)" />
                        </span>
                        <span
                            v-if="server.addresses.length || server.external_id"
                            class="flex flex-wrap gap-x-3 font-mono text-xs"
                        >
                            <span v-if="server.addresses.length"
                                >{{ server.addresses[0]
                                }}<span
                                    v-if="server.addresses.length > 1"
                                    class="font-sans text-muted-foreground"
                                >
                                    {{
                                        $t('+:count more', {
                                            count: String(
                                                server.addresses.length - 1,
                                            ),
                                        })
                                    }}</span
                                ></span
                            >
                            <span v-if="server.external_id"
                                ><span class="font-sans text-muted-foreground"
                                    >{{ $t('Billing service ID') }}:</span
                                >
                                {{ server.external_id }}</span
                            >
                        </span>
                        <span class="text-xs text-muted-foreground">
                            {{ server.package ?? $t('Custom') }} ·
                            <span class="font-mono">{{ server.node }}</span> ·
                            {{ server.location }} ·
                            <span class="font-mono"
                                >{{
                                    server.guest_type === 'lxc' ? 'LXC' : 'VMID'
                                }}
                                {{ server.vmid }}</span
                            >
                        </span>
                    </Link>
                </li>
                <li
                    v-if="servers.data.length === 0"
                    class="px-4 py-10 text-center text-muted-foreground"
                >
                    {{
                        search
                            ? $t('No servers match the search.')
                            : status
                              ? $t('No servers with this status.')
                              : $t('No servers yet.')
                    }}
                </li>
            </ul>

            <div class="hidden overflow-x-auto rounded-xl border @5xl:block">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th v-if="eligible.length" class="w-10">
                                <span class="sr-only">{{
                                    $t('Select servers')
                                }}</span>
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Hostname') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Status') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Billing service ID') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('IP addresses') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Package') }}
                            </th>
                            <th class="px-4 py-3 font-medium">
                                {{ $t('Node') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="server in servers.data"
                            :key="server.uuid"
                            class="border-t hover:bg-muted/30"
                        >
                            <td v-if="eligible.length" class="pl-4">
                                <Checkbox
                                    v-if="server.can_terminate"
                                    :aria-label="
                                        $t('Select server :name', {
                                            name: server.hostname,
                                        })
                                    "
                                    :model-value="
                                        selected.includes(server.uuid)
                                    "
                                    @update:model-value="
                                        toggleServer(server.uuid, $event)
                                    "
                                />
                            </td>
                            <td class="px-4 py-3">
                                <Link
                                    :href="show(server.uuid)"
                                    class="font-medium whitespace-nowrap hover:underline"
                                >
                                    {{ server.vm_name ?? server.hostname }}
                                </Link>
                                <div
                                    v-if="server.vm_name"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ server.hostname }}
                                </div>
                                <div
                                    class="font-mono text-xs text-muted-foreground"
                                >
                                    VMID {{ server.vmid }}
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap gap-1">
                                    <ServerStatusBadge
                                        :status="server.status"
                                    />
                                    <StatusBadge
                                        v-if="server.unprotected"
                                        tone="warning"
                                        label="Anti-spoofing off"
                                    />
                                </div>
                                <ServerPowerState
                                    class="mt-1"
                                    :power="powerOf(server)"
                                />
                            </td>
                            <td class="px-4 py-3 font-mono text-xs">
                                {{ server.external_id ?? '—' }}
                                <div
                                    v-if="server.billing_system"
                                    class="font-sans text-muted-foreground"
                                >
                                    {{ server.billing_system }}
                                </div>
                            </td>
                            <td class="px-4 py-3 font-mono text-xs">
                                <!-- One address per line, never split inside one. -->
                                <div
                                    v-for="address in server.addresses"
                                    :key="address"
                                    class="whitespace-nowrap"
                                >
                                    {{ address }}
                                </div>
                                <template v-if="server.addresses.length === 0"
                                    >—</template
                                >
                            </td>
                            <td class="px-4 py-3">
                                {{ server.package ?? $t('Custom') }}
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    class="font-mono text-xs whitespace-nowrap"
                                    >{{ server.node }}</span
                                >
                                <div class="text-xs text-muted-foreground">
                                    {{ server.location }}
                                </div>
                            </td>
                        </tr>
                        <tr v-if="servers.data.length === 0">
                            <td
                                colspan="6"
                                class="px-4 py-10 text-center text-muted-foreground"
                            >
                                {{
                                    search
                                        ? $t('No servers match the search.')
                                        : status
                                          ? $t('No servers with this status.')
                                          : $t('No servers yet.')
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Pagination :paginator="servers" />
    </div>
</template>

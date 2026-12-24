<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Download, Plus } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import ServerListToolbar from '@/components/admin/ServerListToolbar.vue';
import ServerStatusBadge from '@/components/admin/ServerStatusBadge.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Pagination from '@/components/admin/Pagination.vue';
import Heading from '@/components/Heading.vue';
import ServerPowerState from '@/components/servers/ServerPowerState.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    screenLinks,
    useBulkTermination,
    useServerList,
    type ServerListProps,
} from '@proxmotion/theme-sdk';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Servers', href: screenLinks.servers() }],
    },
});

const props = defineProps<ServerListProps>();
const list = useServerList(props);
const { powerOf, table } = list;
const { rows, empty, keyOf, selection } = table;
const { selected, canSelectAll, canSelect, toggle } = selection;
const {
    targets,
    open: confirming,
    results,
    phrase,
    warning,
    input,
    processing,
    canConfirm,
    error,
    choose: confirmTermination,
    confirm: queueTermination,
} = useBulkTermination(list);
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
                    <Link :href="screenLinks.bulkOperations()">{{
                        $t('Bulk operations')
                    }}</Link>
                </Button>
                <Button variant="outline" as-child>
                    <Link :href="screenLinks.createBatch()">{{
                        $t('Bulk create servers')
                    }}</Link>
                </Button>
                <Button variant="outline" as-child>
                    <Link :href="screenLinks.adopt()">
                        <Download class="h-4 w-4" />
                        {{ $t('Adopt existing VM') }}
                    </Link>
                </Button>
                <Button as-child>
                    <Link :href="screenLinks.createServer()">
                        <Plus class="h-4 w-4" />
                        {{ $t('Create server') }}
                    </Link>
                </Button>
            </div>
        </div>

        <ServerListToolbar :list="list" @choose="confirmTermination" />

        <p
            v-if="error && !confirming"
            role="alert"
            class="text-sm text-destructive"
        >
            {{ error }}
        </p>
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
                        v-if="result.taskHref"
                        :href="result.taskHref"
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
            :description="warning"
            submit-label="Queue deletion"
            :processing="processing"
            :submit-disabled="!canConfirm"
            destructive
            @submit="queueTermination"
        >
            <ul
                class="max-h-60 divide-y overflow-auto rounded-md border text-sm"
            >
                <li
                    v-for="server in targets"
                    :key="keyOf(server)"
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
                    v-model="input"
                    :disabled="processing"
                    autocomplete="off"
                />
                <p v-if="error" class="text-sm text-destructive" role="alert">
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
                    v-for="server in rows"
                    :key="keyOf(server)"
                    class="flex items-center"
                >
                    <Checkbox
                        v-if="canSelect(server.uuid)"
                        class="ml-4"
                        :aria-label="
                            $t('Select server :name', { name: server.hostname })
                        "
                        :model-value="selected.includes(server.uuid)"
                        @update:model-value="
                            toggle(server.uuid, $event === true)
                        "
                    />
                    <Link
                        :href="screenLinks.showServer(server.uuid)"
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
                            <StatusBadge
                                v-else-if="server.card_drift"
                                tone="warning"
                                label="Network card differs"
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
                    v-if="empty"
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
                            <th v-if="canSelectAll" class="w-10">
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
                            v-for="server in rows"
                            :key="keyOf(server)"
                            class="border-t hover:bg-muted/30"
                        >
                            <td v-if="canSelectAll" class="pl-4">
                                <Checkbox
                                    v-if="canSelect(server.uuid)"
                                    :aria-label="
                                        $t('Select server :name', {
                                            name: server.hostname,
                                        })
                                    "
                                    :model-value="
                                        selected.includes(server.uuid)
                                    "
                                    @update:model-value="
                                        toggle(server.uuid, $event === true)
                                    "
                                />
                            </td>
                            <td class="px-4 py-3">
                                <Link
                                    :href="screenLinks.showServer(server.uuid)"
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
                                    <StatusBadge
                                        v-else-if="server.card_drift"
                                        tone="warning"
                                        label="Network card differs"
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
                        <tr v-if="empty">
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

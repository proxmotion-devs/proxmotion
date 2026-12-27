<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { KeyRound, Terminal, Trash2 } from '@lucide/vue';
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui';
import Notice from '@/components/admin/Notice.vue';
import CopyButton from '@/components/admin/CopyButton.vue';
import ServerStatusBadge from '@/components/admin/ServerStatusBadge.vue';
import ServerConfirmation from '@/components/servers/ServerConfirmation.vue';
import Heading from '@/components/Heading.vue';
import FailedTaskNotice from '@/components/servers/FailedTaskNotice.vue';
import PowerControls from '@/components/servers/PowerControls.vue';
import PowerStateBadge from '@/components/servers/PowerStateBadge.vue';
import InternalNotes from '@/components/admin/InternalNotes.vue';
import TaskList from '@/components/servers/TaskList.vue';
import TaskAnnouncer from '@/components/servers/TaskAnnouncer.vue';
import ReinstallContainerDialog from '@/components/servers/ReinstallContainerDialog.vue';
import { Button } from '@/components/ui/button';

import {
    useServerPower,
    useContainerDetails,
    useServerAccess,
    useFormatters,
    type ContainerDetailsProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ContainerDetailsProps>();
const { formatMib } = useFormatters();
const { tab, tabs, busy, elsewhere, notice, blocked } =
    useContainerDetails(props);
const {
    consoleUrl,
    recoveryUrl,
    revealedPassword,
    revealing,
    passwordFailed,
    revealPassword,
    hidePassword,
} = useServerAccess(props, tab);
const controller = useServerPower(() => ({
    server: props.server,
    power: props.live?.power,
    vm: props.live?.vm,
    busy: blocked.value,
}));
</script>

<template>
    <Head :title="server.hostname" />
    <div class="flex flex-col gap-6 p-4">
        <TaskAnnouncer :key="server.uuid" :tasks="tasks" />
        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
            <div class="flex min-w-0 flex-col gap-2">
                <Heading class="mb-0!" :title="server.hostname" />
                <div
                    class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm"
                >
                    <span
                        v-for="address in server.addresses"
                        :key="address"
                        class="flex items-center"
                    >
                        <span class="font-mono">{{ address }}</span>
                        <CopyButton :value="address" label="Copy IP address" />
                    </span>
                    <span>{{ server.location }}</span>
                    <span class="text-muted-foreground"
                        >LXC {{ server.vmid }} · {{ server.node }}</span
                    >
                </div>
                <div
                    class="flex flex-wrap items-center gap-2"
                    data-test="server-state"
                >
                    <ServerStatusBadge :status="server.status" />
                    <PowerStateBadge
                        v-if="
                            server.status === 'active' && live?.vm === 'present'
                        "
                        :power="live.power"
                    />
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-if="consoleUrl"
                    as="a"
                    variant="outline"
                    size="sm"
                    :href="consoleUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <Terminal class="size-4" />
                    {{ $t('Open console') }}
                </Button>
                <PowerControls
                    v-if="server.status === 'active' && live?.vm === 'present'"
                    :power="live.power"
                    :controller="controller"
                    :busy="busy"
                    :server="server.uuid"
                    :hostname="server.hostname"
                    :can-suspend="false"
                />
            </div>
        </div>

        <Notice v-if="notice" tone="danger">{{
            $t(notice.label, notice.params)
        }}</Notice>
        <FailedTaskNotice
            v-if="server.can_retry"
            :tasks="tasks"
            :hostname="server.hostname"
            :can-retry="true"
            :server="server.uuid"
            :rebuild="false"
            @show-tasks="tab = 'tasks'"
        />

        <TabsRoot v-model="tab">
            <TabsList
                class="-mx-4 flex gap-1 overflow-x-auto border-b px-4"
                :aria-label="$t('Server sections')"
            >
                <TabsTrigger
                    v-for="item in tabs"
                    :key="item.value"
                    :value="item.value"
                    class="-mb-px inline-flex shrink-0 items-center gap-1.5 border-b-2 border-transparent px-3 py-2 text-sm font-medium text-muted-foreground outline-none hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 data-[state=active]:border-foreground data-[state=active]:text-foreground"
                    >{{ $t(item.label) }}</TabsTrigger
                >
            </TabsList>
            <TabsContent value="overview" class="mt-4 space-y-4">
                <section
                    v-if="server.status === 'active'"
                    class="flex flex-col gap-3 rounded-xl border p-4"
                    data-test="everyday-tasks"
                >
                    <h2 class="font-medium">{{ $t('Everyday tasks') }}</h2>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="recoveryUrl"
                            as="a"
                            variant="outline"
                            size="sm"
                            :href="recoveryUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            <KeyRound class="size-4" />
                            {{ $t('Recovery console') }}
                        </Button>
                        <ReinstallContainerDialog
                            :key="server.uuid + '-ReinstallContainerDialog'"
                            v-if="server.archive && !server.billing_system"
                            :server="server.uuid"
                            :hostname="server.hostname"
                            :templates="containerTemplates"
                            :disabled="busy || live?.vm !== 'present'"
                        />
                    </div>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                'Use the recovery console if you forgot the container password. It requires Shell console mode in Proxmox.',
                            )
                        }}
                    </p>
                </section>
                <dl
                    class="grid gap-4 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-3"
                >
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ $t('Location') }}
                        </dt>
                        <dd>{{ server.location }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ $t('Cluster') }}
                        </dt>
                        <dd>{{ server.cluster }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ $t('Node') }}
                        </dt>
                        <dd>{{ server.node }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ $t('Storage') }}
                        </dt>
                        <dd>{{ server.storage ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ $t('LXC template archive') }}
                        </dt>
                        <dd class="break-all">{{ server.archive ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ $t('vCPU cores') }}
                        </dt>
                        <dd>{{ server.cpu_cores }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ $t('Memory') }}
                        </dt>
                        <dd>{{ formatMib(server.memory_mib) }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ $t('Root filesystem allocation') }}
                        </dt>
                        <dd>{{ formatMib(server.disk_mib) }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ $t('IP addresses') }}
                        </dt>
                        <dd>{{ server.addresses.join(', ') || '—' }}</dd>
                    </div>
                </dl>
                <section
                    v-if="server.has_password && server.status === 'active'"
                    class="flex flex-col gap-3 rounded-xl border p-4"
                >
                    <h2 class="mb-2 font-medium">
                        {{ $t('Last recorded password') }}
                    </h2>
                    <p class="mb-2 text-sm text-muted-foreground">
                        {{
                            $t(
                                'Password changes made inside the container are not recorded here.',
                            )
                        }}
                    </p>
                    <p v-if="revealedPassword" class="font-mono break-all">
                        {{ revealedPassword }}
                        <Button
                            size="sm"
                            variant="outline"
                            @click="hidePassword"
                            >{{ $t('Hide password') }}</Button
                        >
                    </p>
                    <Button
                        v-else
                        variant="outline"
                        :disabled="revealing"
                        @click="revealPassword"
                    >
                        {{ $t('Show password') }}
                    </Button>
                    <p
                        v-if="passwordFailed"
                        class="mt-2 text-sm text-destructive"
                    >
                        {{ $t('Could not read the root password.') }}
                    </p>
                </section>
                <section
                    v-if="server.can_terminate && !busy && !elsewhere"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4"
                >
                    <ServerConfirmation
                        :server="server.uuid"
                        operation="terminate"
                        :node-lost="server.node_lost"
                        :disabled="busy"
                        :hostname="server.hostname"
                        :icon="Trash2"
                        label="Delete container"
                        title="Delete this container?"
                        description="The container and its root filesystem are deleted on Proxmox and its IP addresses are released."
                        submit-label="Delete container"
                        destructive
                        data-test="server-delete"
                    />
                </section>
            </TabsContent>
            <TabsContent v-if="notes" value="notes" class="mt-4">
                <InternalNotes
                    :key="server.uuid"
                    subject="server"
                    :uuid="server.uuid"
                    :notes="notes"
                />
            </TabsContent>
            <TabsContent value="tasks" class="mt-4">
                <TaskList :tasks="tasks" />
            </TabsContent>
        </TabsRoot>
    </div>
</template>

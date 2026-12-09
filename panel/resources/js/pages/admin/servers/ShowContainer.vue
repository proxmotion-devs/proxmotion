<script setup lang="ts">
import { Head, setLayoutProps, useHttp, usePoll } from '@inertiajs/vue3';
import { KeyRound, Terminal, Trash2 } from '@lucide/vue';
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui';
import { computed, ref, watch } from 'vue';
import Notice from '@/components/admin/Notice.vue';
import CopyButton from '@/components/admin/CopyButton.vue';
import ServerStatusBadge from '@/components/admin/ServerStatusBadge.vue';
import TypedConfirmDialog from '@/components/admin/TypedConfirmDialog.vue';
import Heading from '@/components/Heading.vue';
import FailedTaskNotice from '@/components/servers/FailedTaskNotice.vue';
import PowerControls from '@/components/servers/PowerControls.vue';
import PowerStateBadge from '@/components/servers/PowerStateBadge.vue';
import TaskList from '@/components/servers/TaskList.vue';
import TaskAnnouncer from '@/components/servers/TaskAnnouncer.vue';
import ReinstallContainerDialog from '@/components/servers/ReinstallContainerDialog.vue';
import { Button } from '@/components/ui/button';
import { formatMib } from '@/lib/format';
import {
    destroy,
    console as consolePage,
    index,
    password,
    power,
    recoveryConsole,
    retry,
    show,
} from '@/routes/admin/servers';
import type {
    Option,
    PowerAction,
    ServerStatus,
    TaskProgress,
} from '@/types/admin';

const props = defineProps<{
    server: {
        uuid: string;
        hostname: string;
        vmid: number;
        status: ServerStatus;
        busy: boolean;
        can_retry: boolean;
        can_terminate: boolean;
        has_password: boolean;
        archive: string | null;
        billing_system: string | null;
        cluster: string;
        node: string;
        location: string;
        storage: string | null;
        cpu_cores: number;
        memory_mib: number;
        disk_mib: number;
        addresses: string[];
    };
    tasks: TaskProgress[];
    containerTemplates: Option[];
    live?: {
        power: string | null;
        vm: 'present' | 'missing' | 'elsewhere' | 'moving';
        node: string | null;
    };
}>();

setLayoutProps({
    breadcrumbs: [
        { title: 'Servers', href: index() },
        { title: props.server.hostname, href: show(props.server.uuid) },
    ],
});

const tab = ref('overview');
const hasRunningTask = computed(() =>
    props.tasks.some(
        (task) => task.status === 'queued' || task.status === 'running',
    ),
);
const busy = computed(() => props.server.busy || hasRunningTask.value);
const { start, stop } = usePoll(
    3000,
    { only: ['server', 'tasks', 'live', 'containerTemplates'] },
    { autoStart: false },
);
watch(hasRunningTask, (value) => (value ? start() : stop()), {
    immediate: true,
});

const elsewhere = computed(
    () => props.live?.vm === 'elsewhere' || props.live?.vm === 'moving',
);
const passwordRequest = useHttp();
const revealedPassword = ref<string | null>(null);
const passwordFailed = ref(false);
watch(
    () => {
        const task = props.tasks.find(
            (item) => item.type === 'create' || item.type === 'reinstall',
        );
        return task ? `${task.uuid}:${task.status}` : null;
    },
    () => {
        revealedPassword.value = null;
    },
);

async function revealPassword() {
    passwordFailed.value = false;
    try {
        const response = (await passwordRequest.submit(
            password(props.server.uuid),
        )) as {
            password: string | null;
        };
        revealedPassword.value = response.password;
    } catch {
        passwordFailed.value = true;
    }
}
</script>

<template>
    <Head :title="server.hostname" />
    <div class="flex flex-col gap-6 p-4">
        <TaskAnnouncer :tasks="tasks" />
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
                    v-if="
                        server.status === 'active' &&
                        live?.vm === 'present' &&
                        live.power === 'running' &&
                        !busy
                    "
                    as="a"
                    variant="outline"
                    size="sm"
                    :href="consolePage(server.uuid).url"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <Terminal class="size-4" />
                    {{ $t('Open console') }}
                </Button>
                <PowerControls
                    v-if="server.status === 'active' && live?.vm === 'present'"
                    :power="live.power"
                    :busy="busy"
                    :action="
                        (action: PowerAction) =>
                            power({ server: server.uuid, action })
                    "
                    :hostname="server.hostname"
                    :can-suspend="false"
                />
            </div>
        </div>

        <Notice v-if="live?.vm === 'missing'" tone="danger">
            {{ $t('Proxmox could not find this container in the cluster.') }}
        </Notice>
        <Notice v-else-if="live?.vm === 'elsewhere'" tone="danger">
            {{
                $t('Proxmox reports this container on :node.', {
                    node: live.node ?? '',
                })
            }}
        </Notice>
        <FailedTaskNotice
            v-if="server.can_retry"
            :tasks="tasks"
            :hostname="server.hostname"
            :can-retry="true"
            :retry="retry(server.uuid)"
            :rebuild="null"
            @show-tasks="tab = 'tasks'"
        />

        <TabsRoot v-model="tab">
            <TabsList
                class="-mx-4 flex gap-1 overflow-x-auto border-b px-4"
                :aria-label="$t('Server sections')"
            >
                <TabsTrigger
                    value="overview"
                    class="-mb-px inline-flex shrink-0 items-center gap-1.5 border-b-2 border-transparent px-3 py-2 text-sm font-medium text-muted-foreground outline-none hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 data-[state=active]:border-foreground data-[state=active]:text-foreground"
                >
                    {{ $t('Overview') }}
                </TabsTrigger>
                <TabsTrigger
                    value="tasks"
                    class="-mb-px inline-flex shrink-0 items-center gap-1.5 border-b-2 border-transparent px-3 py-2 text-sm font-medium text-muted-foreground outline-none hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 data-[state=active]:border-foreground data-[state=active]:text-foreground"
                >
                    {{ $t('Tasks') }}
                </TabsTrigger>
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
                            v-if="
                                live?.vm === 'present' &&
                                live.power === 'running' &&
                                !busy
                            "
                            as="a"
                            variant="outline"
                            size="sm"
                            :href="recoveryConsole(server.uuid).url"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            <KeyRound class="size-4" />
                            {{ $t('Recovery console') }}
                        </Button>
                        <ReinstallContainerDialog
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
                    </p>
                    <Button
                        v-else
                        variant="outline"
                        :disabled="passwordRequest.processing"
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
                    <TypedConfirmDialog
                        :action="destroy(server.uuid)"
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
            <TabsContent value="tasks" class="mt-4">
                <TaskList :tasks="tasks" />
            </TabsContent>
        </TabsRoot>
    </div>
</template>

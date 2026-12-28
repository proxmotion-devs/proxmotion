<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, TriangleAlert } from '@lucide/vue';
import {
    MAINTENANCE_STATUS,
    screenLinks,
    useFormatters,
    useMaintenanceWindows,
    type MaintenanceWindowsProps,
} from '@proxmotion/theme-sdk';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import GuideBox from '@/components/admin/GuideBox.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import Pagination from '@/components/admin/Pagination.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

/** Planned maintenance of nodes (docs/adr/0100). */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Node updates', href: screenLinks.nodeUpdates() },
            {
                title: 'Maintenance windows',
                href: screenLinks.maintenanceWindows(),
            },
        ],
    },
});

const props = defineProps<MaintenanceWindowsProps>();
const {
    form,
    planning,
    ending,
    pending,
    busy,
    canManage,
    canEvacuate,
    zone,
    refusal,
    selectNode,
    text,
    checkText,
    plan,
    finishWindow,
    finishAnyway,
    cancel,
} = useMaintenanceWindows(props);
const { formatDateTime } = useFormatters();
const icons = {
    ok: { icon: CircleCheck, tone: 'text-status-success-text' },
    warning: { icon: TriangleAlert, tone: 'text-status-warning-text' },
    failed: { icon: CircleAlert, tone: 'text-status-danger-text' },
};
</script>

<template>
    <Head title="Maintenance windows" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Maintenance windows"
                description="Plan when a node is worked on. No new server is placed on it meanwhile, and the panel checks the node before it takes servers again."
            />
            <Button
                v-if="canManage"
                data-test="plan"
                @click="planning = true"
                >{{ $t('Plan maintenance') }}</Button
            >
        </div>

        <GuideBox id="maintenance-windows" title="How maintenance runs">
            <ol class="list-decimal space-y-1 ps-5">
                <li>
                    {{
                        $t(
                            'At the beginning the node goes into maintenance. If you chose so, its servers move to other nodes of the cluster.',
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'You do the work in Proxmox. The panel installs nothing, stops no server and restarts no node.',
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'At the end the panel compares the node with how it was before. Then it takes new servers again.',
                        )
                    }}
                </li>
            </ol>
        </GuideBox>

        <Notice v-if="refusal" tone="danger">{{ refusal }}</Notice>

        <NativeSelect
            v-if="nodes.length > 1"
            class="w-full sm:w-64"
            :model-value="node?.uuid ?? ''"
            :aria-label="$t('Node')"
            :options="[
                { value: '', label: $t('All nodes') },
                ...nodes.map((n) => ({
                    value: n.uuid,
                    label: `${n.name} (${n.cluster})`,
                })),
            ]"
            @update:model-value="selectNode($event ?? '')"
        />

        <p
            v-if="open.length === 0"
            class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            {{ $t('No maintenance is planned or in progress.') }}
        </p>
        <article
            v-for="w in open"
            :key="w.uuid"
            class="flex flex-col gap-3 rounded-xl border p-4 text-sm"
            data-test="window"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <Link
                        v-if="w.node.uuid"
                        :href="screenLinks.showNode(w.node.uuid)"
                        class="font-medium hover:underline"
                        >{{ w.node.name }}</Link
                    >
                    <span v-else class="font-medium">{{ w.node.name }}</span>
                    <span class="text-muted-foreground">{{
                        w.node.cluster
                    }}</span>
                    <StatusBadge
                        :tone="MAINTENANCE_STATUS[w.status].tone"
                        :label="MAINTENANCE_STATUS[w.status].label"
                    />
                    <StatusBadge
                        v-if="w.overdue"
                        tone="danger"
                        label="Past its planned end"
                    />
                </div>
                <template v-if="canManage">
                    <Button
                        v-if="w.status === 'active'"
                        size="sm"
                        :disabled="pending !== null || w.evacuating"
                        data-test="finish"
                        @click="finishWindow(w)"
                    >
                        <Spinner v-if="busy(w.uuid)" />
                        {{ $t('End maintenance') }}
                    </Button>
                    <Button
                        v-else
                        size="sm"
                        variant="outline"
                        :disabled="pending !== null"
                        data-test="cancel"
                        @click="cancel(w)"
                    >
                        <Spinner v-if="busy(w.uuid)" />
                        {{ $t('Cancel the plan') }}
                    </Button>
                </template>
            </div>
            <p>
                {{ formatDateTime(w.started_at ?? w.starts_at) }} –
                {{ formatDateTime(w.ends_at) }}
                <span v-if="w.by" class="text-muted-foreground">
                    · {{ w.by }}</span
                >
            </p>
            <p v-if="w.reason">{{ w.reason }}</p>
            <p class="text-muted-foreground">
                {{
                    $t('Servers on this node: :count', {
                        count: String(w.servers),
                    })
                }}
                <template v-if="w.operation">
                    ·
                    <Link
                        :href="screenLinks.showBulkOperation(w.operation)"
                        class="text-foreground underline"
                        >{{
                            w.evacuating
                                ? $t('Moving servers…')
                                : $t('Moved servers')
                        }}</Link
                    >
                </template>
                <template v-else-if="w.evacuate && !w.note">
                    · {{ $t('The servers are moved at the beginning.') }}
                </template>
                <template v-if="w.auto_finish">
                    · {{ $t('Ends by itself when every check passes.') }}
                </template>
            </p>
            <p v-if="w.note" class="text-status-warning-text">
                {{ text(w.note) }}
            </p>
            <ul v-if="w.checks.length > 0" class="flex flex-col gap-1">
                <li
                    v-for="check in w.checks"
                    :key="check.key"
                    class="flex items-start gap-2"
                    :data-state="check.state"
                >
                    <component
                        :is="icons[check.state].icon"
                        class="mt-0.5 size-4 shrink-0"
                        :class="icons[check.state].tone"
                        aria-hidden="true"
                    />
                    {{ checkText(check) }}
                </li>
            </ul>
        </article>

        <section
            v-if="history.data.length > 0"
            class="flex flex-col gap-3"
            data-test="history"
        >
            <h2 class="font-medium">{{ $t('Earlier maintenance') }}</h2>
            <ul class="divide-y rounded-xl border text-sm">
                <li
                    v-for="w in history.data"
                    :key="w.uuid"
                    class="flex flex-col gap-1 p-3"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium">{{ w.node.name }}</span>
                        <StatusBadge
                            :tone="MAINTENANCE_STATUS[w.status].tone"
                            :label="MAINTENANCE_STATUS[w.status].label"
                        />
                        <span class="text-muted-foreground">
                            {{ formatDateTime(w.started_at ?? w.starts_at) }} –
                            {{ formatDateTime(w.finished_at ?? w.ends_at) }}
                            <template v-if="w.by"> · {{ w.by }}</template>
                        </span>
                        <Link
                            v-if="w.operation"
                            :href="screenLinks.showBulkOperation(w.operation)"
                            class="underline"
                            >{{ $t('Moved servers') }}</Link
                        >
                    </div>
                    <p v-if="w.reason">{{ w.reason }}</p>
                    <p v-if="w.note" class="text-status-warning-text">
                        {{ text(w.note) }}
                    </p>
                    <p
                        v-for="check in w.checks.filter(
                            (c) => c.state !== 'ok',
                        )"
                        :key="check.key"
                        :class="icons[check.state].tone"
                    >
                        {{ checkText(check) }}
                    </p>
                </li>
            </ul>
            <Pagination :paginator="history" />
        </section>

        <FormDialog
            v-model:open="planning"
            title="Plan maintenance"
            submit-label="Plan maintenance"
            :processing="form.processing"
            @submit="plan"
        >
            <FormField label="Node" for="mw-node" :error="form.errors.node">
                <NativeSelect
                    id="mw-node"
                    v-model="form.node"
                    :options="[
                        { value: '', label: $t('Choose a node.') },
                        ...nodes.map((n) => ({
                            value: n.uuid,
                            label: `${n.name} (${n.cluster})`,
                        })),
                    ]"
                />
            </FormField>
            <div class="grid items-start gap-4 sm:grid-cols-2">
                <FormField
                    label="Beginning"
                    for="mw-start"
                    hint="Leave blank to begin now."
                    :error="form.errors.starts_at"
                >
                    <Input
                        id="mw-start"
                        v-model="form.starts_at"
                        type="datetime-local"
                    />
                </FormField>
                <FormField
                    label="Planned end"
                    for="mw-end"
                    :error="form.errors.ends_at"
                >
                    <Input
                        id="mw-end"
                        v-model="form.ends_at"
                        type="datetime-local"
                    />
                </FormField>
            </div>
            <p class="text-xs text-muted-foreground">
                {{ $t('Panel time zone is :zone.', { zone }) }}
            </p>
            <FormField
                label="Reason (optional)"
                for="mw-reason"
                :error="form.errors.reason"
            >
                <Input id="mw-reason" v-model="form.reason" maxlength="500" />
            </FormField>
            <Label
                v-if="canEvacuate"
                class="flex items-start gap-2 font-normal"
            >
                <Checkbox v-model="form.evacuate" class="mt-0.5" />
                {{
                    $t(
                        'Move its servers to other nodes of the cluster at the beginning. Running servers keep running.',
                    )
                }}
            </Label>
            <FormField
                v-if="form.evacuate"
                label="Servers at once"
                for="mw-concurrency"
                :error="form.errors.concurrency"
            >
                <Input
                    id="mw-concurrency"
                    v-model.number="form.concurrency"
                    type="number"
                    min="1"
                    :max="maxConcurrency"
                />
            </FormField>
            <Label class="flex items-start gap-2 font-normal">
                <Checkbox v-model="form.auto_finish" class="mt-0.5" />
                {{
                    $t(
                        'End by itself at the planned time when every check passes. Otherwise the node waits until somebody ends it.',
                    )
                }}
            </Label>
            <p v-if="refusal" class="text-sm text-status-danger-text">
                {{ refusal }}
            </p>
        </FormDialog>

        <ConfirmDialog
            :open="ending !== null"
            title="End the maintenance although a check failed?"
            :description="
                $t(
                    'New servers can be placed on :node again. Look at the failed checks first.',
                    { node: ending?.node.name ?? '' },
                )
            "
            confirm-label="End maintenance"
            destructive
            @update:open="ending = $event ? ending : null"
            @confirm="finishAnyway"
        />
    </div>
</template>

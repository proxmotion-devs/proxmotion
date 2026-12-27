<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import {
    screenLinks,
    useBulkOperationPlan,
    useFormatters,
    type BulkOperationPlanProps,
} from '@proxmotion/theme-sdk';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import Heading from '@/components/Heading.vue';
import ServerPowerState from '@/components/servers/ServerPowerState.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: screenLinks.servers() },
            { title: 'Bulk operations', href: screenLinks.bulkOperations() },
            { title: 'Plan' },
        ],
    },
});

const props = defineProps<BulkOperationPlanProps>();
const {
    title,
    form,
    refused,
    chosen,
    destinations,
    phrase,
    needsPhrase,
    planning,
    target,
    storage,
    routedConfirmed,
    targetOptions,
    storageOptions,
    toggle,
    canSubmit,
    submit,
} = useBulkOperationPlan(props);
const { formatMib } = useFormatters();
</script>

<template>
    <Head :title="$t(title)" />
    <form class="flex max-w-5xl flex-col gap-6 p-4" @submit.prevent="submit">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                :title="title"
                description="Nothing has started yet. Check what happens to each server, then start."
            />
            <Spinner v-if="planning" />
        </div>

        <Notice v-if="source && source.total > plan.length">
            {{
                $t(
                    'Showing :count of :total servers. Start this one first, then plan the rest.',
                    {
                        count: String(plan.length),
                        total: String(source.total),
                    },
                )
            }}
        </Notice>

        <div v-if="spec.kind !== 'power'" class="grid gap-4 sm:grid-cols-2">
            <div v-if="spec.kind === 'move'" class="grid gap-2">
                <Label for="bulk-target">{{ $t('To node') }}</Label>
                <NativeSelect
                    id="bulk-target"
                    v-model="target"
                    :options="targetOptions"
                    :disabled="planning"
                />
                <p class="text-xs text-muted-foreground">
                    {{
                        $t(
                            'Automatically, each server goes to the node of its cluster with the most free memory that has its networks and a matching storage.',
                        )
                    }}
                </p>
            </div>
            <div v-if="storages.length" class="grid gap-2">
                <Label for="bulk-storage">{{ $t('To storage') }}</Label>
                <NativeSelect
                    id="bulk-storage"
                    v-model="storage"
                    :options="storageOptions"
                    :disabled="planning"
                />
            </div>
            <Label
                v-if="spec.kind === 'move'"
                class="flex items-start gap-2 font-normal sm:col-span-2"
            >
                <Checkbox
                    v-model="routedConfirmed"
                    class="mt-0.5"
                    :disabled="planning"
                />
                {{
                    $t(
                        'The provider routes the routed addresses of these servers to the new node.',
                    )
                }}
            </Label>
        </div>

        <section class="flex flex-col gap-3">
            <h2 class="font-medium">
                {{
                    $t(':chosen of :total servers chosen', {
                        chosen: String(chosen.length),
                        total: String(plan.length),
                    })
                }}
            </h2>
            <Notice v-if="refused.length">
                {{
                    $t(
                        ':count of them cannot be done now; the reason is next to each.',
                        { count: String(refused.length) },
                    )
                }}
            </Notice>
            <ul
                class="divide-y rounded-xl border text-sm"
                :class="{ 'opacity-60': planning }"
                data-test="bulk-plan"
            >
                <li
                    v-for="server in plan"
                    :key="server.uuid"
                    class="flex items-start gap-3 px-4 py-3"
                >
                    <Checkbox
                        class="mt-0.5"
                        :model-value="form.servers.includes(server.uuid)"
                        :disabled="server.refusal !== null"
                        :aria-label="
                            $t('Select server :name', { name: server.hostname })
                        "
                        @update:model-value="
                            toggle(server.uuid, $event === true)
                        "
                    />
                    <div class="min-w-0 flex-1 space-y-1">
                        <p class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <Link
                                :href="screenLinks.showServer(server.uuid)"
                                class="font-medium break-all hover:underline"
                                >{{ server.hostname }}</Link
                            >
                            <span
                                class="font-mono text-xs text-muted-foreground"
                                >VMID {{ server.vmid }}</span
                            >
                            <ServerPowerState :power="server.power" />
                        </p>
                        <p
                            class="flex flex-wrap items-center gap-x-2 font-mono text-xs text-muted-foreground"
                        >
                            <span
                                >{{ server.node }} /
                                {{ server.storage ?? '—' }}</span
                            >
                            <template v-if="server.target">
                                <ArrowRight class="size-3" aria-hidden="true" />
                                <span class="text-foreground"
                                    >{{ server.target }} /
                                    {{ server.target_storage }}</span
                                >
                            </template>
                        </p>
                        <p
                            v-if="server.refusal"
                            class="text-status-warning-text"
                        >
                            {{ server.refusal }}
                        </p>
                        <p v-else class="text-xs text-muted-foreground">
                            {{ server.cpu_cores }} vCPU ·
                            {{ formatMib(server.memory_mib) }}
                            <template v-if="spec.kind !== 'power'">
                                ·
                                {{
                                    server.copies_disk
                                        ? $t('copies a disk of :size', {
                                              size: formatMib(server.disk_mib),
                                          })
                                        : $t('the disk stays where it is')
                                }}
                                <template v-if="spec.kind === 'move'">
                                    ·
                                    {{
                                        server.power === 'running'
                                            ? $t('while it runs')
                                            : $t('while it is off')
                                    }}
                                </template>
                                <template v-if="!server.keeps_vmid">
                                    ·
                                    {{ $t('its VMID may change') }}
                                </template>
                            </template>
                        </p>
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="destinations.length" class="flex flex-col gap-2">
            <h2 class="font-medium">{{ $t('What each node receives') }}</h2>
            <ul class="space-y-1 text-sm">
                <li v-for="row in destinations" :key="row.node">
                    <span class="font-mono">{{ row.node }}</span>:
                    {{
                        $t(
                            ':servers servers, :memory memory, :disk of disks to copy',
                            {
                                servers: String(row.servers),
                                memory: formatMib(row.memory_mib),
                                disk: formatMib(row.disk_mib),
                            },
                        )
                    }}
                </li>
            </ul>
        </section>

        <section class="grid gap-4 rounded-xl border p-4">
            <div class="grid gap-2 sm:max-w-xs">
                <Label for="bulk-concurrency">{{
                    $t('Servers at the same time')
                }}</Label>
                <Input
                    id="bulk-concurrency"
                    v-model.number="form.concurrency"
                    type="number"
                    min="1"
                    :max="maxConcurrency"
                    required
                />
                <p
                    v-if="form.errors.concurrency"
                    role="alert"
                    class="text-sm text-destructive"
                >
                    {{ form.errors.concurrency }}
                </p>
            </div>
            <Label
                v-if="source && spec.kind === 'move' && !source.is_maintenance"
                class="flex items-start gap-2 font-normal"
            >
                <Checkbox v-model="form.maintenance" class="mt-0.5" />
                {{
                    $t(
                        'Put :node into maintenance first, so no new server is placed on it.',
                        { node: source.node },
                    )
                }}
            </Label>
            <div v-if="needsPhrase" class="grid gap-2 sm:max-w-xs">
                <Label for="bulk-confirmation">{{
                    $t('Type :phrase to confirm.', { phrase })
                }}</Label>
                <Input
                    id="bulk-confirmation"
                    v-model="form.confirmation"
                    autocomplete="off"
                />
                <p
                    v-if="form.errors.confirmation"
                    role="alert"
                    class="text-sm text-destructive"
                >
                    {{ form.errors.confirmation }}
                </p>
            </div>
            <p
                v-if="form.errors.servers"
                role="alert"
                class="text-sm text-destructive"
            >
                {{ form.errors.servers }}
            </p>
            <div>
                <Button type="submit" :disabled="!canSubmit">
                    <Spinner v-if="form.processing" />
                    {{
                        $t('Start for :count servers', {
                            count: String(chosen.length),
                        })
                    }}
                </Button>
            </div>
        </section>
    </form>
</template>

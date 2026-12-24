<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useBulkOperationPlan,
    useFormatters,
    type BulkOperationPlanProps,
} from '@proxmotion/theme-sdk';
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
    <section class="grid gap-4">
        <h1>{{ $t(title) }}</h1>
        <p>
            {{
                $t(
                    'Nothing has started yet. Check what happens to each server, then start.',
                )
            }}
        </p>
        <p v-if="source && source.total > plan.length" role="status">
            {{
                $t(
                    'Showing :count of :total servers. Start this one first, then plan the rest.',
                    {
                        count: String(plan.length),
                        total: String(source.total),
                    },
                )
            }}
        </p>
        <form class="grid gap-4" :aria-busy="planning" @submit.prevent="submit">
            <label v-if="spec.kind === 'move'"
                >{{ $t('To node')
                }}<select v-model="target" :disabled="planning">
                    <option
                        v-for="option in targetOptions"
                        :key="option.value"
                        :value="option.value"
                        :disabled="'disabled' in option && option.disabled"
                    >
                        {{ option.label }}
                    </option>
                </select></label
            >
            <label v-if="storages.length"
                >{{ $t('To storage')
                }}<select v-model="storage" :disabled="planning">
                    <option
                        v-for="option in storageOptions"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </select></label
            >
            <label v-if="spec.kind === 'move'"
                ><input
                    v-model="routedConfirmed"
                    type="checkbox"
                    :disabled="planning"
                />
                {{
                    $t(
                        'The provider routes the routed addresses of these servers to the new node.',
                    )
                }}</label
            >
            <h2>
                {{
                    $t(':chosen of :total servers chosen', {
                        chosen: String(chosen.length),
                        total: String(plan.length),
                    })
                }}
            </h2>
            <p v-if="refused.length">
                {{
                    $t(
                        ':count of them cannot be done now; the reason is next to each.',
                        { count: String(refused.length) },
                    )
                }}
            </p>
            <article
                v-for="server in plan"
                :key="server.uuid"
                class="grid gap-1 border p-3"
            >
                <label
                    ><input
                        type="checkbox"
                        :checked="form.servers.includes(server.uuid)"
                        :disabled="server.refusal !== null"
                        @change="
                            toggle(
                                server.uuid,
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    {{ server.hostname }} · VMID {{ server.vmid }}</label
                >
                <span
                    >{{ server.node }} / {{ server.storage ?? '—' }}
                    <template v-if="server.target"
                        >→ {{ server.target }} /
                        {{ server.target_storage }}</template
                    ></span
                >
                <span v-if="server.refusal">{{ server.refusal }}</span>
                <span v-else-if="spec.kind !== 'power'"
                    >{{
                        server.copies_disk
                            ? $t('copies a disk of :size', {
                                  size: formatMib(server.disk_mib),
                              })
                            : $t('the disk stays where it is')
                    }}
                    <template v-if="!server.keeps_vmid"
                        >· {{ $t('its VMID may change') }}</template
                    ></span
                >
                <Link :href="screenLinks.showServer(server.uuid)">{{
                    $t('Details')
                }}</Link>
            </article>
            <p v-for="row in destinations" :key="row.node">
                {{ row.node }}:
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
            </p>
            <label
                >{{ $t('Servers at the same time')
                }}<input
                    v-model.number="form.concurrency"
                    type="number"
                    min="1"
                    :max="maxConcurrency"
                    required
            /></label>
            <label
                v-if="source && spec.kind === 'move' && !source.is_maintenance"
                ><input v-model="form.maintenance" type="checkbox" />
                {{
                    $t(
                        'Put :node into maintenance first, so no new server is placed on it.',
                        { node: source.node },
                    )
                }}</label
            >
            <label v-if="needsPhrase"
                >{{ $t('Type :phrase to confirm.', { phrase })
                }}<input v-model="form.confirmation" autocomplete="off"
            /></label>
            <p v-for="(error, key) in form.errors" :key="key" role="alert">
                {{ error }}
            </p>
            <button :disabled="!canSubmit">
                {{
                    $t('Start for :count servers', {
                        count: String(chosen.length),
                    })
                }}
            </button>
        </form>
    </section>
</template>

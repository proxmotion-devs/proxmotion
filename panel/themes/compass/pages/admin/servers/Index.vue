<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useServerList,
    useBulkActions,
    useBulkTermination,
    type ServerListProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerListProps>();
const list = useServerList(props);
const { actions } = useBulkActions(list);
const { filters, statusFilter, statusOptions, toggleTerminated, table } = list;
const { applied, draft, pending } = filters;
const { selected, state, canSelectAll, toggleAll, canSelect, toggle } =
    table.selection;
const { visible, current, previous, next } = list.pagination;
const {
    choose,
    open,
    targets,
    input,
    processing,
    confirm,
    cancel,
    canConfirm,
    warning,
    phrase,
    error,
    results,
} = useBulkTermination(list);
function powerLabel(power: string | null | undefined) {
    if (power === undefined) return '';
    if (power === 'running') return 'Powered on';
    return power === 'stopped' ? 'Powered off' : 'Power state unknown';
}
</script>
<template>
    <Head :title="$t('Servers')" />
    <section class="grid gap-4">
        <h1>{{ $t('Servers') }}</h1>
        <nav class="flex flex-wrap gap-4">
            <Link :href="screenLinks.createServer()">{{
                $t('Create server')
            }}</Link>
            <Link :href="screenLinks.createBatch()">{{
                $t('Bulk create servers')
            }}</Link>
            <Link :href="screenLinks.bulkOperations()">{{
                $t('Bulk operations')
            }}</Link>
            <Link :href="screenLinks.adopt()">{{
                $t('Adopt existing VM')
            }}</Link>
        </nav>

        <section class="compass-tools" data-compass="server-tools">
            <form
                role="search"
                data-test="server-search"
                class="flex min-w-0 flex-wrap gap-2"
                @submit.prevent="filters.apply"
            >
                <input
                    v-model="draft.search"
                    type="search"
                    :aria-label="$t('Search servers')"
                    :placeholder="$t('Search servers')"
                    class="min-w-0 flex-1 basis-48"
                />
                <button :disabled="pending" type="submit">
                    {{ $t('Search') }}
                </button>
                <button
                    type="button"
                    :disabled="pending"
                    @click="filters.reset"
                >
                    {{ $t('Clear filters') }}
                </button>
            </form>
            <div class="flex flex-wrap items-center gap-4">
                <select
                    v-model="statusFilter"
                    data-test="status-filter"
                    :aria-label="$t('Status')"
                >
                    <option
                        v-for="option in statusOptions"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </select>
                <label v-if="!applied.status"
                    ><input
                        type="checkbox"
                        :checked="applied.showTerminated"
                        @change="
                            toggleTerminated(
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    {{ $t('Show deleted servers') }}</label
                >
            </div>
            <div
                v-if="table.rows.value.length"
                class="flex flex-wrap items-center justify-between gap-3 border-t pt-3"
            >
                <label
                    ><input
                        type="checkbox"
                        data-test="select-all-servers"
                        :checked="state === 'all'"
                        :indeterminate.prop="state === 'some'"
                        :disabled="!canSelectAll"
                        @change="
                            toggleAll(
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    {{ $t('Select eligible servers on this page') }}</label
                >
                <Link
                    v-for="action in actions"
                    :key="action.key"
                    :href="action.href"
                    >{{ $t(action.label) }}</Link
                >
                <button
                    v-if="selected.length"
                    class="text-destructive"
                    type="button"
                    @click="choose()"
                >
                    {{
                        $t('Delete selected servers (:count)', {
                            count: String(selected.length),
                        })
                    }}
                </button>
            </div>
        </section>

        <form
            v-if="open"
            class="grid gap-2 border p-4"
            @submit.prevent="confirm"
            @keydown.esc.prevent="cancel"
        >
            <h2>{{ $t('Delete selected servers?') }}</h2>
            <p>{{ $t(warning) }}</p>
            <ul>
                <li v-for="target in targets" :key="target.uuid">
                    {{ target.hostname ?? target.uuid }} · {{ target.node }} ·
                    VMID {{ target.vmid }}
                </li>
            </ul>
            <label for="bulk-termination-confirmation">{{
                $t('Type :phrase to confirm.', { phrase })
            }}</label>
            <input
                id="bulk-termination-confirmation"
                v-model="input"
                autocomplete="off"
            />
            <button :disabled="!canConfirm || processing">
                {{ $t('Queue deletion') }}
            </button>
            <button type="button" :disabled="processing" @click="cancel">
                {{ $t('Cancel') }}
            </button>
        </form>
        <p role="alert" v-if="error">{{ error }}</p>
        <section v-if="results.length">
            <h2>{{ $t('Bulk deletion results') }}</h2>
            <p v-for="item in results" :key="item.uuid">
                {{ item.hostname ?? item.uuid }}
                <Link v-if="item.taskHref" :href="item.taskHref">{{
                    $t('Queued for deletion · View tasks')
                }}</Link
                ><span v-else>{{ item.reason }}</span>
            </p>
        </section>
        <p v-if="table.empty.value">
            {{
                $t(
                    search
                        ? 'No servers match the search.'
                        : status
                          ? 'No servers with this status.'
                          : 'No servers yet.',
                )
            }}
        </p>
        <article
            class="grid gap-2 border p-4 md:grid-cols-3"
            v-for="s in table.rows.value"
            :key="s.uuid"
        >
            <div>
                <input
                    v-if="canSelect(s.uuid)"
                    type="checkbox"
                    :checked="selected.includes(s.uuid)"
                    :aria-label="
                        $t('Select server :name', {
                            name: s.hostname ?? s.uuid,
                        })
                    "
                    @change="
                        toggle(
                            s.uuid,
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />
                <Link :href="screenLinks.showServer(s.uuid)">{{
                    s.hostname ?? s.uuid
                }}</Link>
            </div>
            <span>{{ s.node }} · VMID {{ s.vmid }} · {{ s.location }}</span>
            <span
                >{{
                    $t(
                        statusOptions.find((o) => o.value === s.status)
                            ?.label ?? s.status,
                    )
                }}
                <span v-if="list.powerOf(s) !== undefined">{{
                    $t(powerLabel(list.powerOf(s)))
                }}</span></span
            >
            <span>{{ s.package ?? $t('Custom') }}</span
            ><span>{{ s.addresses.join(', ') }}</span
            ><span>{{ s.external_id }}</span>
        </article>

        <nav
            v-if="visible"
            class="compass-pager"
            data-test="pagination"
            data-compass="pager"
            :aria-label="$t('Pagination')"
        >
            <template v-for="link in [previous, next]" :key="link.label">
                <span v-if="link === next" aria-current="page">{{
                    $t('Page :page', { page: String(current) })
                }}</span>
                <Link v-if="link.url" :href="link.url" preserve-scroll>{{
                    $t(link.label)
                }}</Link>
                <span
                    v-else
                    aria-disabled="true"
                    class="text-muted-foreground"
                    >{{ $t(link.label) }}</span
                >
            </template>
        </nav>
    </section>
</template>

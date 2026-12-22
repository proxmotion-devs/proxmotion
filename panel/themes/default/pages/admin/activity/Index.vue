<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Download, Filter, X } from '@lucide/vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Pagination from '@/components/admin/Pagination.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    screenLinks,
    useActivityLog,
    useFormatters,
    type ActivityLogProps as Props,
} from '@proxmotion/theme-sdk';

/**
 * The activity log (docs/adr/0067 §5.5): who did what, with what was known
 * of them and the record at the time.
 */
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Activity log', href: screenLinks.activity() }],
    },
});
const props = defineProps<Props>();
const {
    form,
    apply,
    reset,
    only,
    filtered,
    exportUrl,
    actorName,
    sourceLabels,
    resultLabels,
    resultTones,
} = useActivityLog(props);
const { formatDateTime } = useFormatters();
</script>

<template>
    <Head title="Activity log" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Activity log"
            description="Who did what, and to which record. Entries are never changed; you see those your access covers."
        />

        <form
            class="grid gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-4"
            data-test="activity-filters"
            @submit.prevent="apply"
        >
            <div class="flex flex-col gap-1.5 sm:col-span-2">
                <Label for="activity-q">{{ $t('Search') }}</Label>
                <Input
                    id="activity-q"
                    v-model="form.q"
                    :placeholder="$t('Action, person, record or address')"
                    maxlength="100"
                />
            </div>
            <div class="flex flex-col gap-1.5">
                <Label for="activity-action">{{ $t('Action') }}</Label>
                <Input
                    id="activity-action"
                    v-model="form.action"
                    placeholder="server."
                    maxlength="64"
                />
            </div>
            <div class="flex flex-col gap-1.5">
                <Label for="activity-result">{{ $t('Result') }}</Label>
                <NativeSelect
                    id="activity-result"
                    v-model="form.result"
                    :options="[
                        { value: '', label: $t('Any') },
                        ...results.map((value) => ({
                            value,
                            label: $t(resultLabels[value]),
                        })),
                    ]"
                />
            </div>
            <div class="flex flex-col gap-1.5">
                <Label for="activity-source">{{ $t('Source') }}</Label>
                <NativeSelect
                    id="activity-source"
                    v-model="form.source"
                    :options="[
                        { value: '', label: $t('Any') },
                        ...sources.map((value) => ({
                            value,
                            label: $t(sourceLabels[value]),
                        })),
                    ]"
                />
            </div>
            <div class="flex flex-col gap-1.5">
                <Label for="activity-from">{{ $t('From') }}</Label>
                <Input id="activity-from" v-model="form.from" type="date" />
            </div>
            <div class="flex flex-col gap-1.5">
                <Label for="activity-to">{{ $t('To') }}</Label>
                <Input id="activity-to" v-model="form.to" type="date" />
            </div>
            <div class="flex flex-wrap items-end gap-2">
                <Button type="submit">
                    <Filter class="size-4" aria-hidden="true" />
                    {{ $t('Filter') }}
                </Button>
                <Button
                    v-if="filtered"
                    type="button"
                    variant="ghost"
                    @click="reset"
                >
                    <X class="size-4" aria-hidden="true" />
                    {{ $t('Clear') }}
                </Button>
                <Button v-if="exportUrl" as-child variant="outline">
                    <a :href="exportUrl" data-test="activity-export">
                        <Download class="size-4" aria-hidden="true" />
                        {{ $t('Export CSV') }}
                    </a>
                </Button>
            </div>
        </form>

        <div v-if="entries.total > 0" class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2 font-medium">{{ $t('Time') }}</th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Action') }}
                        </th>
                        <th class="px-3 py-2 font-medium">{{ $t('By') }}</th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Record') }}
                        </th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Result') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="entry in entries.data"
                        :key="entry.id"
                        class="border-t align-top"
                        data-test="activity-entry"
                    >
                        <td class="px-3 py-2 whitespace-nowrap">
                            {{ formatDateTime(entry.created_at) }}
                            <span
                                v-if="entry.source"
                                class="block text-xs text-muted-foreground"
                            >
                                {{ $t(sourceLabels[entry.source]) }}
                            </span>
                        </td>
                        <td class="px-3 py-2">
                            <code
                                class="block min-w-36 text-xs wrap-anywhere"
                                >{{ entry.action }}</code
                            >
                            <details
                                v-if="entry.properties"
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                <summary class="cursor-pointer">
                                    {{ $t('Details') }}
                                </summary>
                                <pre
                                    class="mt-1 max-w-md overflow-x-auto break-all whitespace-pre-wrap"
                                    >{{
                                        JSON.stringify(
                                            entry.properties,
                                            null,
                                            2,
                                        )
                                    }}</pre>
                            </details>
                        </td>
                        <td class="px-3 py-2">
                            <button
                                v-if="entry.actor.uuid"
                                type="button"
                                class="text-left underline-offset-2 hover:underline"
                                @click="only(entry.actor.uuid)"
                            >
                                {{ entry.actor.name ?? $t(actorName(entry)) }}
                            </button>
                            <span v-else>{{
                                entry.actor.name ?? $t(actorName(entry))
                            }}</span>
                            <span
                                v-if="entry.actor.email || entry.actor.role"
                                class="block text-xs text-muted-foreground"
                            >
                                {{
                                    [entry.actor.email, entry.actor.role]
                                        .filter(Boolean)
                                        .join(' · ')
                                }}
                            </span>
                            <span
                                v-if="entry.ip_address"
                                class="block text-xs text-muted-foreground"
                                :title="entry.user_agent ?? undefined"
                            >
                                {{ entry.ip_address }}
                            </span>
                        </td>
                        <td class="px-3 py-2">
                            <template v-if="entry.subject.type">
                                <span class="text-xs text-muted-foreground">{{
                                    entry.subject.type
                                }}</span>
                                <button
                                    v-if="entry.subject.uuid"
                                    type="button"
                                    class="block min-w-36 text-left wrap-anywhere underline-offset-2 hover:underline"
                                    @click="only(entry.subject.uuid)"
                                >
                                    {{
                                        entry.subject.label ??
                                        entry.subject.uuid
                                    }}
                                </button>
                                <span v-else class="block">{{
                                    entry.subject.label ?? $t('Unknown')
                                }}</span>
                                <span
                                    v-if="
                                        entry.subject.vmid !== null ||
                                        entry.subject.addresses.length > 0
                                    "
                                    class="block text-xs wrap-anywhere text-muted-foreground"
                                >
                                    {{
                                        [
                                            entry.subject.vmid === null
                                                ? null
                                                : 'VMID ' + entry.subject.vmid,
                                            ...entry.subject.addresses,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')
                                    }}
                                </span>
                            </template>
                            <span v-else class="text-muted-foreground">—</span>
                        </td>
                        <td class="px-3 py-2">
                            <StatusBadge
                                v-if="entry.result"
                                :tone="resultTones[entry.result]"
                                :label="resultLabels[entry.result]"
                            />
                            <StatusBadge
                                v-else
                                tone="neutral"
                                label="Unknown"
                            />
                            <span
                                v-if="entry.result_message"
                                class="mt-1 block text-xs text-muted-foreground"
                            >
                                {{ $t(entry.result_message) }}
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p
            v-else
            class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            {{
                filtered
                    ? $t('No entries match these filters.')
                    : $t('Nothing has been recorded yet.')
            }}
        </p>

        <Pagination :paginator="entries" />
    </div>
</template>

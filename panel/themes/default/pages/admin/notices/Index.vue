<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Check, CheckCheck } from '@lucide/vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Pagination from '@/components/admin/Pagination.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import {
    screenLinks,
    useFormatters,
    useNotices,
    type NoticesProps,
} from '@proxmotion/theme-sdk';

/** The notifications of the panel and where each was sent (docs/adr/0096). */
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Notifications', href: screenLinks.notices() }],
    },
});
const props = defineProps<NoticesProps>();
const {
    form,
    apply,
    show,
    showIncident,
    open,
    pending,
    busy,
    isOpen,
    acknowledge,
    acknowledgeAll,
    failed,
    stateLabels,
    severityLabels,
    severityTones,
    categoryLabels,
    kindLabels,
    channelLabels,
    statusLabels,
    statusTones,
} = useNotices(props);
const { formatDateTime } = useFormatters();
</script>

<template>
    <Head title="Notifications" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Notifications"
            description="What the panel noticed, whether it is over, and where it was sent. You see those your access covers."
        />

        <div class="flex flex-wrap items-end gap-3">
            <div
                class="flex flex-wrap gap-1"
                role="group"
                :aria-label="$t('State')"
            >
                <Button
                    v-for="(label, state) in stateLabels"
                    :key="state"
                    type="button"
                    size="sm"
                    :variant="filters.state === state ? 'default' : 'outline'"
                    :aria-pressed="filters.state === state"
                    :data-test="`state-${state}`"
                    @click="show(state)"
                >
                    {{ $t(label) }}
                </Button>
            </div>
            <div class="flex w-full flex-col gap-1.5 sm:w-44">
                <Label for="notice-severity">{{ $t('Severity') }}</Label>
                <NativeSelect
                    id="notice-severity"
                    v-model="form.severity"
                    :options="[
                        { value: '', label: $t('Any') },
                        ...severities.map((value) => ({
                            value,
                            label: $t(severityLabels[value]),
                        })),
                    ]"
                    @update:model-value="apply"
                />
            </div>
            <div class="flex w-full flex-col gap-1.5 sm:w-44">
                <Label for="notice-category">{{ $t('Category') }}</Label>
                <NativeSelect
                    id="notice-category"
                    v-model="form.category"
                    :options="[
                        { value: '', label: $t('Any') },
                        ...categories.map((value) => ({
                            value,
                            label: $t(categoryLabels[value]),
                        })),
                    ]"
                    @update:model-value="apply"
                />
            </div>
            <Button
                v-if="canAcknowledge && open.length > 1"
                type="button"
                variant="outline"
                class="sm:ml-auto"
                :disabled="pending !== null"
                data-test="acknowledge-all"
                @click="acknowledgeAll"
            >
                <Spinner v-if="busy('all')" />
                <CheckCheck v-else class="size-4" aria-hidden="true" />
                {{ $t('Take care of all on this page') }}
            </Button>
        </div>

        <div
            v-if="filters.incident"
            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 text-sm"
        >
            <p>{{ $t('Only the notifications of one outage are shown.') }}</p>
            <Button
                type="button"
                variant="outline"
                size="sm"
                @click="showIncident(null)"
            >
                {{ $t('Show all notifications') }}
            </Button>
        </div>

        <ul v-if="notices.data.length > 0" class="flex flex-col gap-3">
            <li
                v-for="notice in notices.data"
                :key="notice.uuid"
                class="rounded-xl border p-4"
                data-test="notice"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0 flex-1 basis-64">
                        <div class="flex flex-wrap items-center gap-2">
                            <StatusBadge
                                :tone="severityTones[notice.severity]"
                                :label="severityLabels[notice.severity]"
                            />
                            <span class="text-xs text-muted-foreground">
                                {{ $t(categoryLabels[notice.category]) }} ·
                                {{ formatDateTime(notice.last_at) }}
                                <template v-if="notice.occurrences > 1">
                                    ·
                                    {{
                                        $t(':count times since :time', {
                                            count: String(notice.occurrences),
                                            time: formatDateTime(
                                                notice.first_at,
                                            ),
                                        })
                                    }}
                                </template>
                            </span>
                        </div>
                        <h2 class="mt-2 font-medium wrap-anywhere">
                            <Link
                                v-if="notice.path"
                                :href="notice.path"
                                class="underline-offset-2 hover:underline"
                                >{{ notice.subject }}</Link
                            >
                            <template v-else>{{ notice.subject }}</template>
                        </h2>
                        <p
                            v-for="(line, position) in notice.lines"
                            :key="position"
                            class="mt-1 text-sm wrap-anywhere text-muted-foreground"
                        >
                            {{ line }}
                        </p>
                        <p v-if="notice.held" class="mt-1 text-sm">
                            {{
                                $t(
                                    'Those who know that its storage is out of reach were not told of this.',
                                )
                            }}
                        </p>
                        <Button
                            v-if="notice.incident && !filters.incident"
                            type="button"
                            variant="link"
                            size="sm"
                            class="h-auto px-0 whitespace-normal"
                            data-test="incident"
                            @click="showIncident(notice.incident.uuid)"
                        >
                            {{
                                $t('Others of the same outage: :count', {
                                    count: String(notice.incident.others),
                                })
                            }}
                        </Button>
                    </div>
                    <div class="flex flex-col items-start gap-1 text-xs">
                        <Button
                            v-if="canAcknowledge && isOpen(notice)"
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="pending !== null"
                            data-test="acknowledge"
                            @click="acknowledge(notice)"
                        >
                            <Spinner v-if="busy(notice.uuid)" />
                            <Check v-else class="size-4" aria-hidden="true" />
                            {{ $t('Mark as taken care of') }}
                        </Button>
                        <span v-if="notice.acknowledged_at">{{
                            $t('Taken care of by :name, :time', {
                                name: notice.acknowledged_by ?? '',
                                time: formatDateTime(notice.acknowledged_at),
                            })
                        }}</span>
                        <StatusBadge
                            v-if="notice.resolved_at"
                            tone="success"
                            label="Ended"
                        />
                        <span
                            v-if="notice.resolved_at"
                            class="text-muted-foreground"
                            >{{ formatDateTime(notice.resolved_at) }}</span
                        >
                    </div>
                </div>

                <details class="mt-3 text-sm">
                    <summary class="cursor-pointer text-muted-foreground">
                        {{
                            notice.deliveries.length === 0
                                ? $t('Sent nowhere')
                                : $t('Messages sent: :count', {
                                      count: String(notice.deliveries.length),
                                  })
                        }}
                        <StatusBadge
                            v-if="failed(notice) > 0"
                            tone="danger"
                            label="Failed"
                        />
                    </summary>
                    <p
                        v-if="notice.deliveries.length === 0"
                        class="mt-2 text-xs text-muted-foreground"
                    >
                        {{
                            $t(
                                'No channel was set up for this event, or nobody chose it.',
                            )
                        }}
                    </p>
                    <ul v-else class="mt-2 flex flex-col gap-2">
                        <li
                            v-for="row in notice.deliveries"
                            :key="row.id"
                            class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs"
                        >
                            <StatusBadge
                                :tone="statusTones[row.status]"
                                :label="statusLabels[row.status]"
                            />
                            <span>{{ $t(channelLabels[row.channel]) }}</span>
                            <span v-if="row.recipient" class="wrap-anywhere">{{
                                row.recipient
                            }}</span>
                            <span class="text-muted-foreground"
                                >{{ $t(kindLabels[row.kind]) }} ·
                                {{ formatDateTime(row.at) }}</span
                            >
                            <span
                                v-if="row.error"
                                class="basis-full wrap-anywhere text-destructive"
                                >{{ row.error }}</span
                            >
                        </li>
                    </ul>
                </details>
            </li>
        </ul>
        <p
            v-else
            class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            {{
                filters.state === 'open'
                    ? $t('Nothing is waiting for anyone.')
                    : $t('No notifications match these filters.')
            }}
        </p>

        <Pagination :paginator="notices" />
    </div>
</template>

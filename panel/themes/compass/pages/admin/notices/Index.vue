<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    useFormatters,
    useNotices,
    usePagination,
    type NoticesProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<NoticesProps>();
const {
    form,
    apply,
    showIncident,
    pending,
    isOpen,
    acknowledge,
    stateLabels,
    severityLabels,
    categoryLabels,
    kindLabels,
    channelLabels,
    statusLabels,
} = useNotices(props);
const { formatDateTime } = useFormatters();
const { previous, next } = usePagination(() => props.notices);
</script>
<template>
    <Head :title="$t('Notifications')" />
    <section>
        <h1>{{ $t('Notifications') }}</h1>
        <form @submit.prevent="apply">
            <select v-model="form.state" :aria-label="$t('State')">
                <option
                    v-for="(label, state) in stateLabels"
                    :key="state"
                    :value="state"
                >
                    {{ $t(label) }}
                </option>
            </select>
            <select v-model="form.severity" :aria-label="$t('Severity')">
                <option value="">{{ $t('Any') }}</option>
                <option v-for="value in severities" :key="value" :value="value">
                    {{ $t(severityLabels[value]) }}
                </option>
            </select>
            <select v-model="form.category" :aria-label="$t('Category')">
                <option value="">{{ $t('Any') }}</option>
                <option v-for="value in categories" :key="value" :value="value">
                    {{ $t(categoryLabels[value]) }}
                </option>
            </select>
            <button type="submit">{{ $t('Filter') }}</button>
        </form>
        <p v-if="filters.incident">
            {{ $t('Only the notifications of one outage are shown.') }}
            <button type="button" @click="showIncident(null)">
                {{ $t('Show all notifications') }}
            </button>
        </p>
        <p v-if="notices.data.length === 0">
            {{ $t('No notifications match these filters.') }}
        </p>
        <article v-for="notice in notices.data" :key="notice.uuid">
            <h2>
                <Link v-if="notice.path" :href="notice.path">{{
                    notice.subject
                }}</Link>
                <template v-else>{{ notice.subject }}</template>
            </h2>
            <p>
                {{ $t(severityLabels[notice.severity]) }} ·
                {{ $t(categoryLabels[notice.category]) }} ·
                {{ formatDateTime(notice.last_at) }}
            </p>
            <p v-for="(line, position) in notice.lines" :key="position">
                {{ line }}
            </p>
            <p v-if="notice.held">
                {{
                    $t(
                        'Those who know that its storage is out of reach were not told of this.',
                    )
                }}
            </p>
            <button
                v-if="notice.incident && !filters.incident"
                type="button"
                @click="showIncident(notice.incident.uuid)"
            >
                {{
                    $t('Others of the same outage: :count', {
                        count: String(notice.incident.others),
                    })
                }}
            </button>
            <p v-if="notice.acknowledged_at">
                {{
                    $t('Taken care of by :name, :time', {
                        name: notice.acknowledged_by ?? '',
                        time: formatDateTime(notice.acknowledged_at),
                    })
                }}
            </p>
            <p v-if="notice.resolved_at">
                {{ $t('Ended') }} · {{ formatDateTime(notice.resolved_at) }}
            </p>
            <button
                v-if="canAcknowledge && isOpen(notice)"
                type="button"
                :disabled="pending !== null"
                @click="acknowledge(notice)"
            >
                {{ $t('Mark as taken care of') }}
            </button>
            <ul>
                <li v-for="row in notice.deliveries" :key="row.id">
                    {{ $t(channelLabels[row.channel]) }} {{ row.recipient }} ·
                    {{ $t(kindLabels[row.kind]) }} ·
                    {{ $t(statusLabels[row.status]) }} {{ row.error }}
                </li>
            </ul>
        </article>
        <nav :aria-label="$t('Pagination')">
            <Link v-if="previous.url" :href="previous.url">{{
                $t('Previous')
            }}</Link>
            <Link v-if="next.url" :href="next.url">{{ $t('Next') }}</Link>
        </nav>
    </section>
</template>

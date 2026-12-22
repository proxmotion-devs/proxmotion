<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import StatusBadge from '../../../components/admin/StatusBadge.vue';
import {
    screenLinks,
    useErrorDetails,
    useFormatters,
    type ErrorDetailsProps,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Errors', href: screenLinks.errors() },
            { title: 'Error details' },
        ],
    },
});
const props = defineProps<ErrorDetailsProps>();
const {
    pending,
    resolve,
    reopen,
    check,
    replacements,
    parameters,
    guideUrl,
    helpUrl,
    state,
    verdict,
    end,
    parameterLabels,
    severityLabels,
    severityTones,
    sourceLabels,
} = useErrorDetails(props);
const { formatDateTime } = useFormatters();
</script>
<template>
    <Head title="Error details" />
    <section>
        <h1>{{ $t(error.title, replacements) }}</h1>
        <p>
            <StatusBadge
                :tone="severityTones[error.severity]"
                :label="severityLabels[error.severity]"
            />
            <StatusBadge :tone="state.tone" :label="state.label" />
            {{ error.code }} ·
            {{ $t(sourceLabels[error.source] ?? error.source) }}
        </p>
        <template v-if="canResolve && error.recovered_at === null">
            <button
                v-if="!error.resolved"
                type="button"
                :disabled="pending !== null"
                data-test="resolve-error"
                @click="resolve"
            >
                {{ $t('Resolve for me') }}
            </button>
            <button
                v-else
                type="button"
                :disabled="pending !== null"
                data-test="reopen-error"
                @click="reopen"
            >
                {{ $t('Reopen') }}
            </button>
        </template>
        <h2>{{ $t('Is it solved?') }}</h2>
        <p v-if="verdict" data-test="error-verdict">{{ $t(verdict) }}</p>
        <button
            v-if="error.can_check"
            type="button"
            :disabled="pending !== null"
            data-test="check-error"
            @click="check"
        >
            {{ $t('Check now') }}
        </button>
        <p v-if="error.opened_at">
            {{ $t('Began') }}: {{ formatDateTime(error.opened_at) }}
        </p>
        <p v-if="error.recovered_at">
            {{ $t('Ended') }}: {{ formatDateTime(error.recovered_at) }}
            <template v-if="error.lasted"
                >·
                {{
                    $t('Lasted :duration', { duration: error.lasted })
                }}</template
            >
        </p>
        <h2>{{ $t('What happened') }}</h2>
        <p>{{ $t(error.explanation, replacements) }}</p>
        <pre v-if="error.summary" class="break-words whitespace-pre-wrap">{{
            error.summary
        }}</pre>
        <h2>{{ $t('How to fix') }}</h2>
        <ol class="list-decimal pl-5" data-test="error-steps">
            <li v-for="step in error.steps" :key="step">
                {{ $t(step, replacements) }}
            </li>
        </ol>
        <a
            v-if="guideUrl"
            :href="guideUrl"
            class="underline"
            target="_blank"
            rel="noopener noreferrer"
            >{{ $t('Read the guide') }}</a
        >
        <a v-if="helpUrl" :href="helpUrl" class="underline">{{
            $t('Open Help')
        }}</a>
        <h2>{{ $t('Details') }}</h2>
        <p v-if="error.subject.label">
            {{ $t('Record') }}:
            <Link v-if="error.href" :href="error.href" class="underline">{{
                error.subject.label
            }}</Link>
            <template v-else>{{ error.subject.label }}</template>
        </p>
        <p v-if="error.place">{{ $t('Place') }}: {{ error.place }}</p>
        <p v-for="[key, value] in parameters" :key="key">
            {{ $t(parameterLabels[key] ?? key) }}: {{ value }}
        </p>
        <p>
            {{ $t('Occurrences') }}: {{ error.occurrences }}
            <template v-if="error.lasting">({{ error.lasting }})</template>
        </p>
        <p>
            {{ $t('First seen') }}: {{ formatDateTime(error.first_seen_at) }} ·
            {{ $t('Last seen') }}: {{ formatDateTime(error.last_seen_at) }}
        </p>
        <template v-if="episodes && episodes.length > 0">
            <h2>{{ $t('It was there before') }}</h2>
            <p
                v-for="episode in episodes"
                :key="episode.id"
                data-test="error-episodes"
            >
                <StatusBadge
                    :tone="end(episode.ended_by).tone"
                    :label="end(episode.ended_by).label"
                />
                {{ formatDateTime(episode.opened_at) }} –
                {{ formatDateTime(episode.ended_at) }} · ×{{
                    episode.occurrences
                }}
            </p>
        </template>
        <template v-if="samples.length > 0">
            <h2>{{ $t('Latest occurrences') }}</h2>
            <article
                v-for="sample in samples"
                :key="sample.uuid"
                data-test="error-sample"
            >
                <p class="text-xs text-muted-foreground">
                    {{ formatDateTime(sample.occurred_at) }}
                    <template v-if="sample.reference">
                        ·
                        {{
                            $t('Reference: :reference', {
                                reference: sample.reference,
                            })
                        }}
                    </template>
                </p>
                <pre
                    v-if="sample.sample"
                    class="break-words whitespace-pre-wrap"
                    >{{ sample.sample }}</pre>
            </article>
        </template>
    </section>
</template>

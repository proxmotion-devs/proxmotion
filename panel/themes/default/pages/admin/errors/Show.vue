<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    screenLinks,
    useErrorDetails,
    useFormatters,
    type ErrorDetailsProps as Props,
} from '@proxmotion/theme-sdk';

/** One error (docs/adr/0073): what it means, how to fix it, what it said. */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Errors', href: screenLinks.errors() },
            { title: 'Error details' },
        ],
    },
});
const props = defineProps<Props>();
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

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-4">
        <header class="flex flex-wrap items-start justify-between gap-3">
            <div class="flex min-w-0 flex-col gap-2">
                <h1 class="text-xl font-semibold tracking-tight">
                    {{ $t(error.title, replacements) }}
                </h1>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <StatusBadge
                        :tone="severityTones[error.severity]"
                        :label="severityLabels[error.severity]"
                    />
                    <StatusBadge :tone="state.tone" :label="state.label" />
                    <code class="text-xs">{{ error.code }}</code>
                </div>
            </div>
            <template v-if="canResolve && error.recovered_at === null">
                <Button
                    v-if="!error.resolved"
                    :disabled="pending !== null"
                    data-test="resolve-error"
                    @click="resolve"
                >
                    <Spinner v-if="pending === 'resolve'" />
                    {{ $t('Resolve for me') }}
                </Button>
                <Button
                    v-else
                    variant="outline"
                    :disabled="pending !== null"
                    data-test="reopen-error"
                    @click="reopen"
                >
                    <Spinner v-if="pending === 'reopen'" />
                    {{ $t('Reopen') }}
                </Button>
            </template>
        </header>

        <section class="rounded-xl border p-4" data-test="error-verdict">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="flex items-center gap-2 font-medium">
                        {{ $t('Is it solved?') }}
                        <StatusBadge :tone="state.tone" :label="state.label" />
                    </h2>
                    <p v-if="verdict" class="mt-2 text-sm">
                        {{ $t(verdict) }}
                    </p>
                </div>
                <Button
                    v-if="error.can_check"
                    variant="outline"
                    :disabled="pending !== null"
                    data-test="check-error"
                    @click="check"
                >
                    <Spinner v-if="pending === 'check'" />
                    {{ $t('Check now') }}
                </Button>
            </div>
            <dl class="mt-3 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-3">
                <div v-if="error.opened_at">
                    <dt class="text-muted-foreground">{{ $t('Began') }}</dt>
                    <dd>{{ formatDateTime(error.opened_at) }}</dd>
                </div>
                <div v-if="error.recovered_at">
                    <dt class="text-muted-foreground">{{ $t('Ended') }}</dt>
                    <dd>{{ formatDateTime(error.recovered_at) }}</dd>
                </div>
                <div v-else>
                    <dt class="text-muted-foreground">{{ $t('Last seen') }}</dt>
                    <dd>{{ formatDateTime(error.last_seen_at) }}</dd>
                </div>
                <div v-if="error.lasted">
                    <dt class="text-muted-foreground">{{ $t('Lasted') }}</dt>
                    <dd>{{ error.lasted }}</dd>
                </div>
            </dl>
        </section>

        <section class="rounded-xl border p-4">
            <h2 class="font-medium">{{ $t('What happened') }}</h2>
            <p class="mt-2 text-sm">
                {{ $t(error.explanation, replacements) }}
            </p>
            <pre
                v-if="error.summary"
                class="mt-3 max-h-60 overflow-auto rounded-md bg-muted p-3 text-xs break-words whitespace-pre-wrap"
                >{{ error.summary }}</pre>
        </section>

        <section class="rounded-xl border p-4" data-test="error-steps">
            <h2 class="font-medium">{{ $t('How to fix') }}</h2>
            <ol class="mt-2 flex list-decimal flex-col gap-1.5 pl-5 text-sm">
                <li v-for="step in error.steps" :key="step">
                    {{ $t(step, replacements) }}
                </li>
            </ol>
            <p
                v-if="guideUrl || helpUrl"
                class="mt-3 flex flex-wrap gap-4 text-sm"
            >
                <a
                    v-if="guideUrl"
                    :href="guideUrl"
                    class="underline underline-offset-2"
                    target="_blank"
                    rel="noopener noreferrer"
                    >{{ $t('Read the guide') }}</a
                >
                <a
                    v-if="helpUrl"
                    :href="helpUrl"
                    class="underline underline-offset-2"
                    >{{ $t('Open Help') }}</a
                >
            </p>
        </section>

        <section class="rounded-xl border p-4">
            <h2 class="font-medium">{{ $t('Details') }}</h2>
            <dl class="mt-2 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                <div v-if="error.subject.label">
                    <dt class="text-muted-foreground">{{ $t('Record') }}</dt>
                    <dd class="break-all">
                        <Link
                            v-if="error.href"
                            :href="error.href"
                            class="underline underline-offset-2"
                            >{{ error.subject.label }}</Link
                        >
                        <template v-else>{{ error.subject.label }}</template>
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ $t('Source') }}</dt>
                    <dd>
                        {{ $t(sourceLabels[error.source] ?? error.source) }}
                    </dd>
                </div>
                <div v-for="[key, value] in parameters" :key="key">
                    <dt class="text-muted-foreground">
                        {{ $t(parameterLabels[key] ?? key) }}
                    </dt>
                    <dd class="break-all">{{ value }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('Occurrences') }}
                    </dt>
                    <dd class="tabular-nums">
                        {{ error.occurrences }}
                        <span
                            v-if="error.lasting"
                            class="block text-xs text-muted-foreground"
                            >{{ error.lasting }}</span
                        >
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('First seen') }}
                    </dt>
                    <dd>{{ formatDateTime(error.first_seen_at) }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">{{ $t('Last seen') }}</dt>
                    <dd>{{ formatDateTime(error.last_seen_at) }}</dd>
                </div>
                <div v-if="error.place">
                    <dt class="text-muted-foreground">{{ $t('Place') }}</dt>
                    <dd>{{ error.place }}</dd>
                </div>
            </dl>
        </section>

        <section
            v-if="episodes && episodes.length > 0"
            class="rounded-xl border p-4"
            data-test="error-episodes"
        >
            <h2 class="font-medium">{{ $t('It was there before') }}</h2>
            <ul class="mt-2 flex flex-col gap-2 text-sm">
                <li
                    v-for="episode in episodes"
                    :key="episode.id"
                    class="flex flex-wrap items-center gap-x-3 gap-y-1 border-t pt-2"
                >
                    <StatusBadge
                        :tone="end(episode.ended_by).tone"
                        :label="end(episode.ended_by).label"
                    />
                    <span
                        >{{ formatDateTime(episode.opened_at) }} –
                        {{ formatDateTime(episode.ended_at) }}</span
                    >
                    <span class="text-muted-foreground">
                        ×{{ episode.occurrences }}
                        <template v-if="episode.lasted">
                            ·
                            {{
                                $t('Lasted :duration', {
                                    duration: episode.lasted,
                                })
                            }}
                        </template>
                    </span>
                </li>
            </ul>
        </section>

        <section v-if="samples.length > 0" class="rounded-xl border p-4">
            <h2 class="font-medium">{{ $t('Latest occurrences') }}</h2>
            <p class="mt-1 text-sm text-muted-foreground">
                {{
                    $t(
                        'Not every repeat is kept in detail. Secrets are removed.',
                    )
                }}
            </p>
            <article
                v-for="sample in samples"
                :key="sample.uuid"
                class="mt-3 border-t pt-3 text-sm"
                data-test="error-sample"
            >
                <p class="text-xs text-muted-foreground">
                    {{ formatDateTime(sample.occurred_at) }}
                    <template v-if="sample.stage">
                        · {{ sample.stage }}
                    </template>
                    <template v-if="sample.release">
                        · {{ sample.release }}
                    </template>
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
                    class="mt-1 max-h-60 overflow-auto rounded-md bg-muted p-3 text-xs break-words whitespace-pre-wrap"
                    >{{ sample.sample }}</pre>
            </article>
        </section>
    </div>
</template>

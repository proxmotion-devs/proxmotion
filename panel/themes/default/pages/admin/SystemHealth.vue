<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import GuideBox from '@/components/admin/GuideBox.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    screenLinks,
    useSystemHealth,
    type SystemHealthProps,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'System health', href: screenLinks.systemHealth() },
        ],
    },
});
const props = defineProps<SystemHealthProps>();
const {
    groups,
    fixable,
    problem,
    failures,
    removeFailures,
    removing,
    pending,
    date,
    replacements,
    healthLabels,
    healthTones,
    healthNames,
} = useSystemHealth(props);
</script>
<template>
    <Head title="System health" />
    <main class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <Heading
            title="System health"
            description="Observations from the panel runtime, refreshed every 30 seconds."
        />
        <GuideBox id="system-health" title="Understanding system health">
            {{
                $t(
                    'These checks describe what PHP can observe. Configuration presence does not prove service readiness. Host services require the optional host agent. Directory sizes may be cached for five minutes; counting stops early in large ones, and unreadable ones show unknown.',
                )
            }}
        </GuideBox>
        <section
            v-for="group in groups"
            :key="group.key"
            class="flex flex-col gap-3"
            :data-test="`health-${group.key}`"
        >
            <h2 class="font-semibold">
                {{ $t(group.title) }} ({{ group.checks.length }})
            </h2>
            <div class="grid items-start gap-3 md:grid-cols-2">
                <article
                    v-for="check in group.checks"
                    :key="check.key"
                    class="rounded-xl border p-4"
                    :class="group.key === 'attention' && 'md:col-span-2'"
                    :data-test="check.key"
                >
                    <div class="flex items-center justify-between gap-3">
                        <h3 class="font-medium">
                            {{ $t(healthNames[check.key] ?? check.key) }}
                        </h3>
                        <StatusBadge
                            :tone="healthTones[check.status]"
                            :label="healthLabels[check.status]"
                        />
                    </div>
                    <p class="mt-2 text-sm">
                        {{ $t(check.message, replacements(check.parameters)) }}
                    </p>
                    <p
                        v-if="fixable(check)"
                        class="mt-2 text-sm text-muted-foreground"
                    >
                        {{ $t('How to fix') }}: {{ $t(check.hint) }}
                    </p>
                    <a
                        v-if="check.guide"
                        :href="`https://github.com/proxmotion-devs/proxmotion/blob/main/${check.guide}`"
                        class="text-sm underline"
                        target="_blank"
                        rel="noopener noreferrer"
                        >{{ $t('Read the guide') }}</a
                    >
                    <dl
                        v-if="
                            check.details &&
                            check.details.length > 0 &&
                            failures(check).length === 0
                        "
                        class="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-xs"
                    >
                        <template
                            v-for="detail in check.details"
                            :key="detail.label"
                        >
                            <dt class="break-all text-muted-foreground">
                                {{ $t(detail.label) }}
                            </dt>
                            <dd class="text-right break-all tabular-nums">
                                {{
                                    detail.date
                                        ? date(detail.value)
                                        : detail.value
                                }}
                            </dd>
                        </template>
                    </dl>
                    <ul
                        v-if="failures(check).length > 0"
                        class="mt-3 divide-y border-t"
                        data-test="failed-jobs"
                    >
                        <li
                            v-for="group in failures(check)"
                            :key="group.key"
                            class="flex flex-wrap items-start justify-between gap-3 py-3"
                        >
                            <div class="min-w-0 flex-1 text-sm">
                                <p class="font-medium">
                                    {{ group.job }}
                                    <span class="text-muted-foreground"
                                        >×{{ group.count }}</span
                                    >
                                </p>
                                <p class="break-words">
                                    {{ group.cause || group.exception }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ group.exception }} ·
                                    {{
                                        group.count > 1
                                            ? $t(':from to :to', {
                                                  from: date(group.first_at),
                                                  to: date(group.last_at),
                                              })
                                            : date(group.last_at)
                                    }}
                                </p>
                            </div>
                            <Button
                                v-if="canRemoveFailedJobs"
                                variant="outline"
                                size="sm"
                                :disabled="pending !== null"
                                @click="removeFailures(group)"
                            >
                                <Spinner v-if="removing(group.key)" />
                                {{ $t('Remove') }}
                            </Button>
                        </li>
                    </ul>
                    <p v-if="problem(check)" class="mt-3 text-xs">
                        <Link
                            :href="screenLinks.showError(problem(check)!.uuid)"
                            class="underline underline-offset-2"
                        >
                            <template v-if="problem(check)!.recovered_at">
                                {{
                                    $t('Last problem ended :time', {
                                        time: date(
                                            problem(check)!.recovered_at!,
                                        ),
                                    })
                                }}
                            </template>
                            <template v-else-if="problem(check)!.opened_at">
                                {{
                                    $t('Problem since :time', {
                                        time: date(problem(check)!.opened_at!),
                                    })
                                }}
                            </template>
                            <template v-else>{{
                                $t('Error details')
                            }}</template>
                        </Link>
                    </p>
                    <p class="mt-2 text-xs text-muted-foreground">
                        {{ $t('Observed at') }}:
                        {{
                            check.observed_at
                                ? date(check.observed_at)
                                : $t('Unknown')
                        }}
                    </p>
                </article>
            </div>
        </section>
    </main>
</template>

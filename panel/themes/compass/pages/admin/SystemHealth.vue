<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import GuideBox from '../../components/admin/GuideBox.vue';
import StatusBadge from '../../components/admin/StatusBadge.vue';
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
defineProps<SystemHealthProps>();
const { date, replacements, healthLabels, healthTones, healthNames } =
    useSystemHealth();
</script>
<template>
    <Head title="System health" />
    <main class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <h1>{{ $t('System health') }}</h1>
        <p>
            {{
                $t(
                    'Observations from the panel runtime, refreshed every 30 seconds.',
                )
            }}
        </p>
        <GuideBox id="system-health" title="Understanding system health">
            {{
                $t(
                    'These checks describe what PHP can observe. Configuration presence does not prove service readiness. Host services require the optional host agent. Directory sizes may be cached for five minutes; large or unreadable directories show unknown.',
                )
            }}
        </GuideBox>
        <section
            v-for="check in checks"
            :key="check.key"
            class="rounded-xl border p-4"
            :data-test="check.key"
        >
            <div class="flex items-center justify-between gap-3">
                <h2 class="font-medium">
                    {{ $t(healthNames[check.key] ?? 'Database table') }}
                </h2>
                <StatusBadge
                    :tone="healthTones[check.status]"
                    :label="healthLabels[check.status]"
                />
            </div>
            <p class="mt-2 text-sm">
                {{ $t(check.message, replacements(check.parameters)) }}
            </p>
            <p class="mt-2 text-sm text-muted-foreground">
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
            <p class="mt-2 text-xs text-muted-foreground">
                {{ $t('Observed at') }}:
                {{
                    check.observed_at ? date(check.observed_at) : $t('Unknown')
                }}
            </p>
        </section>
    </main>
</template>

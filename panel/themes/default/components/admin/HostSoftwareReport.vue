<script setup lang="ts">
import { computed, ref } from 'vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import {
    useFormatters,
    type HostSoftwareView,
    type RemediatedAdvisory,
} from '@proxmotion/theme-sdk';

/**
 * The software around the panel (docs/adr/0095): versions, support periods
 * and published advisories, with the vendors' guidance. Nothing here
 * changes the host.
 */
const props = defineProps<{
    report: HostSoftwareView;
    remediated: RemediatedAdvisory[];
}>();
const { formatDateTime } = useFormatters();
const SHOWN = 10;
const all = ref(false);
const findings = computed(() =>
    all.value ? props.report.findings : props.report.findings.slice(0, SHOWN),
);
</script>

<template>
    <section
        class="min-w-0 space-y-4 rounded-xl border p-4 text-sm wrap-anywhere"
        data-test="host-software"
    >
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="text-base font-semibold">
                {{ $t('Host software and security notices') }}
            </h2>
            <p v-if="report.checked" class="text-muted-foreground">
                {{ $t('Last successful check') }} ·
                {{ formatDateTime(report.checked) }}
            </p>
        </div>
        <p class="text-muted-foreground">
            {{
                $t(
                    'The panel compares version numbers with public advisories and support periods. It scans nothing and never updates the host; follow the makers’ guidance.',
                )
            }}
        </p>
        <p v-if="report.status" role="status">{{ $t(report.status) }}</p>

        <div v-if="report.findings.length > 0" class="space-y-3">
            <article
                v-for="row in findings"
                :key="row.id"
                class="space-y-1 border-t pt-3"
                data-test="host-advisory"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <StatusBadge :tone="row.tone" :label="row.label" />
                    <StatusBadge
                        :tone="row.appliesTone"
                        :label="row.appliesLabel"
                    />
                    <a
                        :href="row.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="underline"
                        >{{ row.cve ?? row.id }}</a
                    >
                    <span class="font-mono">{{ row.name }}</span>
                    <span v-if="row.published" class="text-muted-foreground">{{
                        row.published
                    }}</span>
                </div>
                <p>{{ row.summary }}</p>
                <p class="text-muted-foreground">
                    {{
                        row.fixed
                            ? $t('Fixed in :version', { version: row.fixed })
                            : $t('No fixed release known yet.')
                    }}
                    <span v-if="row.fixedOn">
                        · {{ $t('Release date') }} {{ row.fixedOn }}</span
                    >
                </p>
            </article>
            <Button
                v-if="report.findings.length > SHOWN"
                type="button"
                variant="outline"
                size="sm"
                :aria-expanded="all"
                @click="all = !all"
            >
                {{
                    all
                        ? $t('Show fewer')
                        : $t('Show all :count', {
                              count: String(report.findings.length),
                          })
                }}
            </Button>
        </div>

        <details v-if="report.software.length" class="border-t pt-3">
            <summary class="cursor-pointer font-medium">
                {{ $t('Installed software and support') }} ·
                {{ report.software.length }}
            </summary>
            <div v-if="report.software.length > 0" class="overflow-x-auto">
                <table class="w-full">
                    <thead class="text-left text-muted-foreground">
                        <tr>
                            <th class="py-1 pr-3 font-medium">
                                {{ $t('Software') }}
                            </th>
                            <th class="py-1 pr-3 font-medium">
                                {{ $t('Version') }}
                            </th>
                            <th class="py-1 pr-3 font-medium">
                                {{ $t('Support') }}
                            </th>
                            <th class="py-1 pr-3 font-medium">
                                {{ $t('Advisories') }}
                            </th>
                            <th class="py-1 font-medium">
                                {{ $t('Guidance') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in report.software"
                            :key="row.product + row.version"
                            class="border-t align-top"
                        >
                            <td class="py-2 pr-3 font-medium">
                                {{ row.name }}
                            </td>
                            <td class="py-2 pr-3">
                                {{ row.version ?? $t('Unknown') }}
                                <span
                                    v-if="row.support.behind"
                                    class="block text-xs text-muted-foreground"
                                >
                                    {{
                                        $t('Newest of its series: :version', {
                                            version: row.support.latest ?? '',
                                        })
                                    }}
                                </span>
                            </td>
                            <td class="py-2 pr-3">
                                <StatusBadge
                                    :tone="row.support.tone"
                                    :label="row.support.label"
                                />
                                <span
                                    v-if="row.support.ends"
                                    class="block text-xs text-muted-foreground"
                                >
                                    {{ row.support.ends }}
                                </span>
                            </td>
                            <td class="py-2 pr-3">
                                {{
                                    row.compared ? row.open : $t('Not compared')
                                }}
                            </td>
                            <td class="py-2">
                                <a
                                    :href="row.guidance"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="underline"
                                    >{{ $t('Open') }}</a
                                >
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="report.software.length > 0" class="text-muted-foreground">
                {{
                    report.compose
                        ? $t(
                              'PHP, nginx and Node.js come with the panel’s images and are updated with the panel. Update MariaDB and Redis by pulling their images, and Docker with the host’s package manager.',
                          )
                        : $t(
                              'Update these with the host’s package manager, for example apt update and apt upgrade. Distributions fix security problems without changing the version number, so an advisory may already be fixed.',
                          )
                }}
            </p>
        </details>
        <div v-if="report.offered.length > 0" class="space-y-2 border-t pt-3">
            <h3 class="font-medium">
                {{ $t('Operating systems offered to customers') }}
            </h3>
            <ul class="grid gap-2 sm:grid-cols-2">
                <li
                    v-for="row in report.offered"
                    :key="row.name"
                    class="flex flex-wrap items-center gap-2"
                >
                    {{ row.name }}
                    <StatusBadge
                        :tone="row.support.tone"
                        :label="row.support.label"
                    />
                    <span
                        v-if="row.support.ends"
                        class="text-xs text-muted-foreground"
                        >{{ row.support.ends }}</span
                    >
                </li>
            </ul>
        </div>

        <details v-if="remediated.length > 0" class="border-t pt-3">
            <summary class="cursor-pointer font-medium">
                {{
                    $t('No longer found: :count', {
                        count: String(remediated.length),
                    })
                }}
            </summary>
            <ul class="mt-2 space-y-1 text-muted-foreground">
                <li v-for="row in remediated" :key="row.id">
                    {{ row.cve ?? row.id }} · {{ row.name }} ·
                    {{ formatDateTime(row.on) }}
                </li>
            </ul>
        </details>
    </section>
</template>

<script setup lang="ts">
import HostSoftwareReport from '@/components/admin/HostSoftwareReport.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import {
    useFormatters,
    type HostSoftwareView,
    type UpdatesProps,
    type useUpdates,
} from '@proxmotion/theme-sdk';

defineProps<{
    vulnerabilities: UpdatesProps['vulnerabilities'];
    findings: ReturnType<typeof useUpdates>['findings']['value'];
    vulnerabilityStatus: string | null;
    hostSoftware: HostSoftwareView | null;
}>();
defineEmits<{ review: [version: string] }>();
const { formatDateTime: date } = useFormatters();
</script>

<template>
    <HostSoftwareReport
        v-if="hostSoftware"
        :report="hostSoftware"
        :remediated="[
            ...hostSoftware.remediated,
            ...(vulnerabilities?.remediated ?? []),
        ]"
    />
    <section
        v-if="vulnerabilities"
        class="min-w-0 space-y-3 rounded-xl border p-4 text-sm wrap-anywhere"
        data-test="vulnerabilities"
    >
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="text-base font-semibold">
                {{ $t('Panel component vulnerabilities') }}
            </h2>
            <p v-if="vulnerabilities.checked" class="text-muted-foreground">
                {{ $t('Last successful check') }} ·
                {{ date(vulnerabilities.checked) }}
            </p>
        </div>
        <p v-if="vulnerabilityStatus" role="status">
            {{ $t(vulnerabilityStatus) }}
        </p>
        <article
            v-for="row in findings"
            :key="row.id"
            class="grid min-w-0 gap-2 border-t pt-3 md:grid-cols-[1fr_auto]"
        >
            <div class="min-w-0 space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <StatusBadge :tone="row.tone" :label="row.label" />
                    <a
                        :href="row.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="underline"
                        >{{ row.cve ?? row.id }}</a
                    >
                    <span v-if="row.published" class="text-muted-foreground">{{
                        row.published
                    }}</span>
                </div>
                <p
                    v-for="pkg in row.packages"
                    :key="pkg.ecosystem + pkg.name + pkg.version"
                    class="font-mono"
                >
                    {{ pkg.name }} {{ pkg.version }} · {{ pkg.ecosystem }}
                </p>
                <p>{{ row.summary }}</p>
            </div>
            <Button
                v-if="row.fixed"
                type="button"
                variant="outline"
                class="h-auto justify-self-start text-left whitespace-normal"
                data-test="review-fix"
                @click="$emit('review', row.fixed)"
            >
                {{ $t('Fixed in :version', { version: row.fixed }) }} ·
                {{ $t('Review upgrade') }}
            </Button>
            <p v-else class="text-muted-foreground">
                {{ $t('No fixed release known yet.') }}
            </p>
        </article>
    </section>
</template>

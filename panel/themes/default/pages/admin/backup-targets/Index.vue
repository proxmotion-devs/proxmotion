<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import BackupDestination from '@/components/admin/BackupDestination.vue';
import { screenLinks, type BackupTargetProps } from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Backup targets', href: screenLinks.backupTargets() },
        ],
    },
});
defineProps<BackupTargetProps>();
</script>
<template>
    <Head title="Backup targets" />
    <div class="grid gap-5 p-4">
        <div class="flex flex-wrap justify-between gap-3">
            <Heading
                title="Backup targets"
                description="Configure a reader on the cluster first. Enable customer destinations on each package."
            />
            <BackupDestination v-if="manage" :google="google" />
        </div>
        <p class="text-sm text-muted-foreground">
            {{
                $t(
                    'Exports survive source deletion. Retention changes apply to new copies. Add a new target to change the connection.',
                )
            }}
        </p>
        <p v-if="!targets.length">{{ $t('No backup targets yet.') }}</p>
        <div
            v-for="target in targets"
            :key="target.uuid"
            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4"
        >
            <div class="grid gap-1">
                <strong>{{ target.name }}</strong>
                <span class="text-sm text-muted-foreground"
                    >{{
                        target.type === 'google'
                            ? 'Google Drive'
                            : target.type.toUpperCase()
                    }}
                    · {{ target.is_active ? $t('Active') : $t('Disabled') }} ·
                    {{
                        target.customers
                            ? $t('Selected packages')
                            : $t('Administrators only')
                    }}
                    ·
                    {{
                        target.retention_days
                            ? $t('Keep for :days days', {
                                  days: String(target.retention_days),
                              })
                            : $t('Keep indefinitely')
                    }}</span
                >
            </div>
            <BackupDestination v-if="manage" :target="target" />
        </div>
    </div>
</template>

<script setup lang="ts">
import Notice from '@/components/admin/Notice.vue';
import { useFormatters } from '@proxmotion/theme-sdk';
import type { ClusterHaSnapshot } from '@proxmotion/theme-sdk';

defineProps<{
    snapshot: ClusterHaSnapshot | null;
    syncError: string | null;
    clusterSyncFailed: boolean;
}>();

const { formatDateTime } = useFormatters();
</script>

<template>
    <section class="flex flex-col gap-4">
        <Notice v-if="syncError || clusterSyncFailed">
            <p>{{ $t('The latest HA status could not be read.') }}</p>
            <p v-if="syncError === 'permission' && !clusterSyncFailed">
                {{
                    $t(
                        'The Proxmox API token needs Sys.Audit on / to read HA status.',
                    )
                }}
            </p>
            <p v-if="snapshot">
                {{ $t('Showing the last successful HA sync.') }}
            </p>
        </Notice>
        <p v-else-if="!snapshot" class="text-sm text-muted-foreground">
            {{ $t('HA status will appear after the next cluster sync.') }}
        </p>

        <template v-if="snapshot">
            <dl class="grid gap-4 rounded-lg border p-4 text-sm sm:grid-cols-3">
                <div>
                    <dt class="text-muted-foreground">{{ $t('Quorum') }}</dt>
                    <dd :class="{ 'text-destructive': !snapshot.quorate }">
                        {{
                            $t(
                                snapshot.quorate
                                    ? 'Quorum available'
                                    : 'No quorum',
                            )
                        }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('HA manager') }}
                    </dt>
                    <dd>{{ snapshot.manager ?? $t('Not reported') }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('Last successful HA sync') }}
                    </dt>
                    <dd>{{ formatDateTime(snapshot.synced_at) }}</dd>
                </div>
            </dl>
            <div class="overflow-x-auto rounded-lg border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-4 py-2">
                                {{ $t('VPS') }}
                            </th>
                            <th scope="col" class="px-4 py-2">
                                {{ $t('Node') }}
                            </th>
                            <th scope="col" class="px-4 py-2">
                                {{ $t('Requested state') }}
                            </th>
                            <th scope="col" class="px-4 py-2">
                                {{ $t('Observed state') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="resource in snapshot.resources"
                            :key="resource.sid"
                            class="border-t"
                        >
                            <td class="px-4 py-2">
                                <span
                                    v-if="resource.name"
                                    class="mr-2 font-medium"
                                    >{{ resource.name }}</span
                                >
                                <span class="font-mono">{{
                                    resource.sid
                                }}</span>
                            </td>
                            <td class="px-4 py-2">
                                {{ resource.node ?? '—' }}
                            </td>
                            <td class="px-4 py-2">{{ resource.requested }}</td>
                            <td
                                class="px-4 py-2"
                                :class="{
                                    'text-destructive':
                                        resource.observed === 'error',
                                }"
                            >
                                {{ resource.observed ?? $t('Not reported') }}
                            </td>
                        </tr>
                        <tr v-if="snapshot.resources.length === 0">
                            <td
                                colspan="4"
                                class="px-4 py-6 text-center text-muted-foreground"
                            >
                                {{
                                    $t(
                                        'No VPS is configured for HA on this cluster.',
                                    )
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
    </section>
</template>

<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    screenLinks,
    useStorageCapabilities,
    type StorageCapabilitiesProps,
} from '@proxmotion/theme-sdk';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Clusters', href: screenLinks.clusters() },
            {
                title: 'Storage capabilities',
                href: screenLinks.storageCapabilities(),
            },
        ],
    },
});
const props = defineProps<StorageCapabilitiesProps>();
const { rows } = useStorageCapabilities(props);
</script>

<template>
    <Head :title="$t('Storage capabilities')" />
    <section
        data-compass="storage-capabilities/Index"
        class="compass-panel grid gap-4"
    >
        <h1>{{ $t('Storage capabilities') }}</h1>
        <p>
            {{
                $t(
                    'What the panel can do with each storage, by its type and its settings in Proxmox. The panel follows the same rules when it creates, moves, grows and restores servers.',
                )
            }}
        </p>
        <p
            v-if="!rows.length"
            class="rounded-lg border border-dashed p-8 text-center"
        >
            {{ $t('No storages found yet.') }}
        </p>
        <div v-else class="overflow-x-auto rounded-lg border">
            <table class="w-full text-left text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2">{{ $t('Storage') }}</th>
                        <th class="px-3 py-2">{{ $t('Holds') }}</th>
                        <th class="px-3 py-2">{{ $t('VM disks') }}</th>
                        <th class="px-3 py-2">{{ $t('Snapshots') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in rows"
                        :key="row.key"
                        class="border-t align-top"
                        data-test="storage-capability"
                    >
                        <td class="px-3 py-2">
                            <strong class="break-words">{{ row.name }}</strong>
                            <p>
                                {{ row.type
                                }}<template v-if="row.shared">
                                    · {{ $t('Shared') }}</template
                                >
                            </p>
                            <p class="text-xs text-muted-foreground">
                                {{ row.cluster.name }}
                            </p>
                            <p
                                class="text-xs break-words text-muted-foreground"
                            >
                                {{ row.nodes.join(', ') }}
                            </p>
                        </td>
                        <td class="px-3 py-2">
                            <ul class="grid gap-1">
                                <li v-for="line in row.holds" :key="line">
                                    {{ $t(line) }}
                                </li>
                            </ul>
                            <span v-if="!row.holds.length">—</span>
                        </td>
                        <td class="px-3 py-2">
                            <ul class="grid gap-1">
                                <li v-for="line in row.disks" :key="line">
                                    {{ $t(line) }}
                                </li>
                            </ul>
                            <span v-if="!row.disks.length">—</span>
                        </td>
                        <td class="px-3 py-2">
                            <ul class="grid gap-1">
                                <li v-for="line in row.snapshots" :key="line">
                                    {{ $t(line) }}
                                </li>
                            </ul>
                            <span v-if="!row.snapshots.length">—</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</template>

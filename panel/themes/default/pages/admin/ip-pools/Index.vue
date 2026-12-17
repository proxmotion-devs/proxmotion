<script setup lang="ts">
import {
    useIpPools,
    type IpPoolsProps,
    networkRemoval,
    networkLinks,
    screenLinks,
} from '@proxmotion/theme-sdk';
import { Head, Link } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import IpPoolFormDialog from '@/components/admin/IpPoolFormDialog.vue';
import GuideBox from '@/components/admin/GuideBox.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'IP pools', href: screenLinks.ipPools() }],
    },
});

defineProps<IpPoolsProps>();
const { dialogOpen, modelLabel } = useIpPools();
const removeItem = networkRemoval.pool;
</script>

<template>
    <Head title="IP pools" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="IP pools"
                description="Address blocks servers get their IPs from."
            />
            <Button
                :disabled="locations.length === 0"
                @click="dialogOpen = true"
            >
                <Plus class="h-4 w-4" />
                {{ $t('Add IP pool') }}
            </Button>
        </div>

        <GuideBox
            id="ip-pools"
            title="How to add an IP pool"
            topic="getting-started"
        >
            <ul>
                <li>
                    {{
                        $t(
                            "Bridged: the subnet is on the node's bridge and servers use its gateway. Routed: single addresses routed to the node, e.g. failover IPs.",
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'Enter the network, gateway and the Proxmox bridge (and VLAN tag, if any). In a shared data-centre subnet, add only the addresses that are yours.',
                        )
                    }}
                </li>
                <li>
                    {{
                        $t(
                            'An IPv6 pool is optional: without one, servers get IPv4 only.',
                        )
                    }}
                </li>
            </ul>
        </GuideBox>

        <p
            v-if="locations.length === 0"
            class="rounded-lg border border-dashed p-4 text-sm text-muted-foreground"
        >
            {{ $t('Create a location before adding an IP pool.') }}
            <Link :href="screenLinks.locations()" class="font-medium underline">
                {{ $t('Locations') }}
            </Link>
        </p>

        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-3 font-medium">{{ $t('Name') }}</th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Network') }}
                        </th>
                        <th class="px-4 py-3 font-medium">{{ $t('Model') }}</th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Location') }}
                        </th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Addresses') }}
                        </th>
                        <th class="px-4 py-3 text-right font-medium">
                            {{ $t('Actions') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="pool in pools"
                        :key="pool.uuid"
                        class="border-t hover:bg-muted/30"
                    >
                        <td class="px-4 py-3">
                            <Link
                                :href="networkLinks.ipPool(pool.uuid)"
                                class="font-medium hover:underline"
                            >
                                {{ pool.name }}
                            </Link>
                            <StatusBadge
                                v-if="!pool.is_active"
                                tone="neutral"
                                label="Inactive"
                                class="ml-2"
                            />
                        </td>
                        <td class="px-4 py-3 font-mono text-xs">
                            {{ pool.network }}
                            <span class="text-muted-foreground"
                                >IPv{{ pool.version }}</span
                            >
                        </td>
                        <td class="px-4 py-3">
                            {{ $t(modelLabel(pool.network_model)) }}
                        </td>
                        <td class="px-4 py-3">{{ pool.location.name }}</td>
                        <td class="px-4 py-3">
                            {{ pool.addresses_count }}
                            <span
                                v-if="pool.assigned_count"
                                class="text-muted-foreground"
                            >
                                ({{
                                    $t(':count assigned', {
                                        count: String(pool.assigned_count),
                                    })
                                }})
                            </span>
                            <span
                                v-if="pool.reserved_count"
                                class="text-muted-foreground"
                            >
                                ({{
                                    $t(':count reserved', {
                                        count: String(pool.reserved_count),
                                    })
                                }})
                            </span>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-1">
                                <Button variant="outline" size="sm" as-child>
                                    <Link
                                        :href="networkLinks.ipPool(pool.uuid)"
                                    >
                                        {{ $t('Details') }}
                                    </Link>
                                </Button>
                                <DeletePrompt
                                    :submit="
                                        (finish) =>
                                            removeItem(pool.uuid, finish)
                                    "
                                    :name="pool.name"
                                    description="The pool and all of its addresses are deleted."
                                />
                            </div>
                        </td>
                    </tr>
                    <tr v-if="pools.length === 0">
                        <td
                            colspan="6"
                            class="px-4 py-10 text-center text-muted-foreground"
                        >
                            {{ $t('No IP pools yet.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <IpPoolFormDialog
        v-model:open="dialogOpen"
        :pool="null"
        :locations="locations"
        :dns-providers="dnsProviders"
    />
</template>

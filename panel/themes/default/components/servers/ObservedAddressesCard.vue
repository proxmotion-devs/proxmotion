<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { RefreshCw } from '@lucide/vue';
import {
    screenLinks,
    useObservedAddresses,
    type ObservedAddressesProps,
} from '@proxmotion/theme-sdk';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

/** What the guest agent reports from inside the server (docs/adr/0089). */
const props = defineProps<ObservedAddressesProps>();
const { loading, reload, stateLabels, stateTones, formatDateTime } =
    useObservedAddresses(props);
defineEmits<{ assign: [address: string] }>();
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border p-4"
        data-test="observed-addresses"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="font-medium">{{ $t('Seen inside the server') }}</h2>
                <p class="text-xs text-muted-foreground">
                    {{
                        $t(
                            'What the guest agent reports, for comparison. Nothing is assigned or changed until you do it.',
                        )
                    }}
                </p>
            </div>
            <Button
                variant="outline"
                size="sm"
                :disabled="loading || observed === undefined"
                @click="reload"
            >
                <RefreshCw
                    class="h-4 w-4"
                    :class="{ 'animate-spin': loading }"
                />
                {{ $t('Read again') }}
            </Button>
        </div>

        <p v-if="observed === undefined" class="text-sm text-muted-foreground">
            {{ $t('Asking the guest agent…') }}
        </p>
        <p
            v-else-if="observed === null || !observed.available"
            class="text-sm text-muted-foreground"
        >
            {{
                observed === null
                    ? $t('Server not running')
                    : $t('The guest agent did not answer.')
            }}
        </p>
        <template v-else>
            <p
                class="flex flex-wrap gap-x-3 text-xs text-muted-foreground"
                data-test="observed-system"
            >
                <span v-if="observed.hostname" class="font-mono">{{
                    observed.hostname
                }}</span>
                <span v-if="observed.system">{{ observed.system }}</span>
                <span>{{ formatDateTime(observed.observed_at) }}</span>
            </p>
            <Notice v-if="observed.missing.length" tone="warning">
                {{
                    $t(
                        'Assigned here but not seen inside the server: :addresses',
                        { addresses: observed.missing.join(', ') },
                    )
                }}
            </Notice>
            <ul class="flex flex-col divide-y text-sm">
                <li
                    v-for="(item, index) in observed.interfaces"
                    :key="index"
                    class="flex flex-col gap-1 py-2 first:pt-0 last:pb-0"
                >
                    <p
                        class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground"
                    >
                        <span class="font-medium">{{ item.name }}</span>
                        <Badge
                            v-if="item.card !== null"
                            variant="outline"
                            class="font-mono"
                            :title="$t('Network card')"
                            >net{{ item.card }}</Badge
                        >
                        <span v-if="item.mac" class="font-mono">{{
                            item.mac
                        }}</span>
                    </p>
                    <p
                        v-for="address in item.addresses"
                        :key="address.address"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <span class="font-mono break-all">{{
                            address.address
                        }}</span>
                        <StatusBadge
                            :tone="stateTones[address.state]"
                            :label="stateLabels[address.state]"
                        />
                        <Link
                            v-if="address.server"
                            :href="screenLinks.showServer(address.server.uuid)"
                            class="text-xs underline-offset-4 hover:underline"
                            >{{ address.server.hostname }}</Link
                        >
                        <span
                            v-else-if="address.pool"
                            class="text-xs text-muted-foreground"
                            >{{ address.pool }}</span
                        >
                        <Button
                            v-if="
                                canAssign &&
                                address.pool &&
                                address.state === 'unmanaged'
                            "
                            variant="outline"
                            size="sm"
                            @click="$emit('assign', address.address)"
                        >
                            {{ $t('Assign…') }}
                        </Button>
                    </p>
                </li>
                <li
                    v-if="observed.interfaces.length === 0"
                    class="text-muted-foreground"
                >
                    {{ $t('No IP addresses.') }}
                </li>
            </ul>
        </template>
    </section>
</template>

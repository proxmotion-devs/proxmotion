<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useLocale,
    useObservedAddresses,
    type ObservedAddressesProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ObservedAddressesProps>();
const { t } = useLocale();
const { loading, reload, stateLabels, formatDateTime } =
    useObservedAddresses(props);
defineEmits<{ assign: [address: string] }>();
</script>
<template>
    <section class="grid gap-2" data-test="observed-addresses">
        <h2>{{ t('Seen inside the server') }}</h2>
        <p>
            {{
                t(
                    'What the guest agent reports, for comparison. Nothing is assigned or changed until you do it.',
                )
            }}
        </p>
        <button :disabled="loading || observed === undefined" @click="reload">
            {{ t('Read again') }}
        </button>
        <p v-if="observed === undefined">{{ t('Asking the guest agent…') }}</p>
        <p v-else-if="observed === null">{{ t('Server not running') }}</p>
        <p v-else-if="!observed.available">
            {{ t('The guest agent did not answer.') }}
        </p>
        <template v-else>
            <p>
                {{ observed.hostname }} · {{ observed.system }} ·
                {{ formatDateTime(observed.observed_at) }}
            </p>
            <p v-if="observed.missing.length" role="alert">
                {{
                    t(
                        'Assigned here but not seen inside the server: :addresses',
                        { addresses: observed.missing.join(', ') },
                    )
                }}
            </p>
            <template v-for="(item, index) in observed.interfaces" :key="index">
                <h3>
                    {{ item.name }}
                    <template v-if="item.card !== null"
                        >· net{{ item.card }}</template
                    >
                    {{ item.mac }}
                </h3>
                <p v-for="address in item.addresses" :key="address.address">
                    <code>{{ address.address }}</code> ·
                    {{ t(stateLabels[address.state]) }}
                    <Link
                        v-if="address.server"
                        :href="screenLinks.showServer(address.server.uuid)"
                        >{{ address.server.hostname }}</Link
                    >
                    <span v-else>{{ address.pool }}</span>
                    <button
                        v-if="
                            canAssign &&
                            address.pool &&
                            address.state === 'unmanaged'
                        "
                        @click="$emit('assign', address.address)"
                    >
                        {{ t('Assign…') }}
                    </button>
                </p>
            </template>
        </template>
    </section>
</template>

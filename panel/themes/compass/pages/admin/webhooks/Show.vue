<script setup lang="ts">
import { ref } from 'vue';
import { useWebhook, type WebhookProps } from '@proxmotion/theme-sdk';
import WebhookEditor from '../../../components/admin/WebhookEditor.vue';
import Pagination from '../../../components/admin/Pagination.vue';
const props = defineProps<WebhookProps>();
const {
    newSecret,
    dismissSecret,
    editOpen,
    replaceOpen,
    expanded,
    pending,
    sendTest,
    retryDelivery,
    remove,
    replaceSecret,
    prettyPayload,
} = useWebhook(props);
const deleting = ref<string | null>(null);
</script>
<template>
    <section>
        <h1>{{ billingSystem.name }} · {{ endpoint.url }}</h1>
        <p v-if="newSecret">
            <code>{{ newSecret }}</code
            ><button @click="dismissSecret">{{ $t('Close') }}</button>
        </p>
        <button @click="editOpen = true">{{ $t('Edit') }}</button>
        <WebhookEditor
            v-model:open="editOpen"
            :system="billingSystem.uuid"
            :events="events"
            :endpoint="endpoint"
        />
        <button :disabled="!!pending" @click="sendTest">
            {{ $t('Send test event') }}
        </button>
        <button @click="replaceOpen = true">{{ $t('Replace secret') }}</button>
        <section v-if="replaceOpen">
            {{ $t('Replace the signing secret?')
            }}<button :disabled="!!pending" @click="replaceSecret">
                {{ $t('Replace secret') }}</button
            ><button @click="replaceOpen = false">{{ $t('Cancel') }}</button>
        </section>
        <button @click="deleting = endpoint.uuid">{{ $t('Delete') }}</button>
        <section v-if="deleting === endpoint.uuid">
            {{ endpoint.url
            }}<button
                :disabled="!!pending"
                @click="remove(() => (deleting = null))"
            >
                {{ $t('Delete') }}</button
            ><button @click="deleting = null">{{ $t('Cancel') }}</button>
        </section>
        <article v-for="item in deliveries.data" :key="item.uuid">
            <button
                @click="expanded = expanded === item.uuid ? null : item.uuid"
            >
                {{ item.event }} · {{ item.status }}
            </button>
            <pre v-if="expanded === item.uuid">{{
                prettyPayload(item.payload)
            }}</pre>
            <button
                v-if="item.status !== 'pending'"
                :disabled="!!pending"
                @click="retryDelivery(item.uuid)"
            >
                {{ $t('Send again') }}
            </button>
        </article>
        <Pagination :paginator="deliveries" />
    </section>
</template>

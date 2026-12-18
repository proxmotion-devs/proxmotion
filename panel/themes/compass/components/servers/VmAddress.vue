<script setup lang="ts">
import {
    useServerRdns,
    useRemoveAddress,
    useLocale,
    type ServerAddress,
} from '@proxmotion/theme-sdk';
const props = defineProps<{
    server: string;
    item: ServerAddress;
    disabled: boolean;
    rdns: boolean;
}>();
const { t } = useLocale();
const base = { server: props.server, address: props.item.address };
const ptr = useServerRdns({
    ...base,
    get ptr() {
        return props.item.ptr;
    },
    get disabled() {
        return !props.rdns;
    },
});
const remove = useRemoveAddress({
    ...base,
    get disabled() {
        return props.disabled || props.item.primary;
    },
});
</script>
<template>
    <div>
        <code>{{ item.address }}</code>
        <button v-if="rdns" @click="ptr.openDialog">
            {{ t('Reverse DNS') }}
        </button>
        <form v-if="rdns && ptr.open.value" @submit.prevent="ptr.submit">
            <input
                v-model="ptr.form.hostname"
                :aria-label="t('Hostname')"
            /><button>{{ t('Save') }}</button>{{ ptr.form.errors.hostname }}
        </form>
        <template v-if="!item.primary"
            ><button
                v-if="!remove.open.value"
                :disabled="disabled"
                @click="remove.open.value = true"
            >
                {{ t('Remove') }}
            </button>
            <template v-else
                ><button @click="remove.open.value = false">
                    {{ t('Cancel') }}</button
                ><button :disabled="disabled" @click="remove.confirm">
                    {{ t('Remove') }} {{ item.address }}</button
                >{{ remove.errors.value.addresses }}</template
            ></template
        >
    </div>
</template>

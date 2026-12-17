<script setup lang="ts">
import {
    useLocale,
    type ServerDetailsProps,
    type useServerDetails,
} from '@proxmotion/theme-sdk';
const props = defineProps<{
    page: ServerDetailsProps;
    details: ReturnType<typeof useServerDetails>;
}>();
const { t } = useLocale();
const server = props.page.server.uuid;
import { useServerSshKeys } from '@proxmotion/theme-sdk';
const {
    shown,
    readError,
    readFromServer,
    reading,
    unmanaged,
    error,
    newKeys,
    openAdd,
    adding,
    add,
    full,
} = useServerSshKeys({
    server,
    get sshKeys() {
        return props.page.sshKeys;
    },
    get changing() {
        return props.details.changingSshKeys.value;
    },
    get disabled() {
        return props.details.vmBlocked.value || props.details.agentDown.value;
    },
});
</script>
<template>
    <section class="space-y-3">
        <h2>{{ t('SSH keys') }}</h2>
        <p v-for="row in shown" :key="row.key.fingerprint">
            {{ row.key.comment }} · {{ row.key.fingerprint }}
        </p>
        <fieldset
            :disabled="
                details.vmBlocked.value ||
                details.agentDown.value ||
                details.changingSshKeys.value
            "
        >
            <button :disabled="reading" @click="readFromServer">
                {{ t('Read from the server') }}
            </button>
            <p v-for="key in unmanaged" :key="key.fingerprint">
                {{ key.fingerprint }}
            </p>
            <button v-if="!adding" :disabled="full" @click="openAdd">
                {{ t('Add') }}
            </button>
            <form v-else @submit.prevent="add">
                <textarea
                    v-model="newKeys"
                    :aria-label="t('SSH keys')"
                /><button>{{ t('Save') }}</button>
            </form>
        </fieldset>
        <p role="alert">{{ error || readError }}</p>
    </section>
</template>

<script setup lang="ts">
import {
    useBackupDestination,
    type BackupTargetProps,
} from '@proxmotion/theme-sdk';
defineProps<BackupTargetProps>();
const { show, open, form, save } = useBackupDestination();
</script>
<template>
    <div v-for="target in targets" :key="target.uuid">
        {{ target.name }}
        <button v-if="manage" @click="show(target)">{{ $t('Edit') }}</button>
    </div>
    <form v-if="open" @submit.prevent="save">
        <input v-model="form.name" /><button :disabled="form.processing">
            {{ $t('Save changes') }}
        </button>
    </form>
</template>

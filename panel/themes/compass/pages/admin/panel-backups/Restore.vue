<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    usePanelBackupRestore,
    type PanelBackupRestoreProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<PanelBackupRestoreProps>();
const { form, allowed, canConfirm, submit } = usePanelBackupRestore(props);
</script>
<template>
    <Head :title="$t('Restore the panel')" />
    <section>
        <h1>{{ $t('Restore the panel') }}</h1>
        <p role="alert" v-if="error">{{ $t(error.key, error.replace) }}</p>
        <dl v-if="preview">
            <dt>{{ $t('Panel version') }}</dt>
            <dd>{{ preview.panel_version }}</dd>
            <dt>APP_KEY</dt>
            <dd>
                {{
                    $t(
                        preview.app_key_matches
                            ? 'Matches this panel'
                            : 'Differs from this panel',
                    )
                }}
            </dd>
        </dl>
        <form v-if="allowed" @submit.prevent="submit">
            <label
                >{{ $t('Type :name to confirm.', { name: confirmation }) }}
                <input v-model="form.confirm" autocomplete="off"
            /></label>
            <span role="alert" v-if="form.errors.confirm">{{
                form.errors.confirm
            }}</span>
            <button :disabled="!canConfirm">
                {{ $t('Restore the panel') }}
            </button>
        </form>
    </section>
</template>

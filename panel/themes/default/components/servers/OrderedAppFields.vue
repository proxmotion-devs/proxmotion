<script setup lang="ts">
import {
    type OrderedAppFieldsProps,
    useOrderedApp,
} from '@proxmotion/theme-sdk';

import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import AppInputFields from '@/components/servers/AppInputFields.vue';

/**
 * An optional app installed once a new or reinstalled server has booted
 * (docs/adr/0016 §5): only the apps that fit the chosen OS template are
 * listed. The panel checks the rest (resources, network model, inputs).
 */
const props = defineProps<OrderedAppFieldsProps>();

const app = defineModel<string>('app', { required: true });
const inputs = defineModel<Record<string, string | number | boolean>>(
    'inputs',
    { required: true },
);

const { selectOptions, selected } = useOrderedApp(props, app, inputs);
</script>

<template>
    <FormField
        v-if="options.length > 0"
        label="App"
        for="app"
        :error="errors.app"
        hint="Optional. Installed through the guest agent once the server has booted."
    >
        <NativeSelect id="app" v-model="app" :options="selectOptions" />
    </FormField>

    <AppInputFields
        v-if="selected"
        v-model="inputs"
        :inputs="selected.inputs"
        :errors="errors"
        error-prefix="app_inputs"
        id-prefix="app_input"
    />
</template>

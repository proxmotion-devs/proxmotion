<script setup lang="ts">
import {
    useDeviceForm,
    useFormatters,
    useLocale,
    type DeviceFormProps,
} from '@proxmotion/theme-sdk';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';

/** Adds or changes a device of an extension (docs/adr/0109 §9). */
const props = defineProps<DeviceFormProps>();
const emit = defineEmits<{ close: [] }>();
const {
    form,
    signsIn,
    responsibles,
    found,
    pinned,
    askCertificate,
    trust,
    submit,
    settingError,
} = useDeviceForm(props, () => emit('close'));
const { t } = useLocale();
const { formatDateTime } = useFormatters();
</script>

<template>
    <FormDialog
        :open="true"
        :title="device ? 'Edit device' : 'Add device'"
        description="The panel sends requests only to this address."
        :processing="form.processing"
        :submit-label="device ? 'Save' : 'Add device'"
        @update:open="(open) => open || emit('close')"
        @submit="submit"
    >
        <FormField label="Name" for="device-name" :error="form.errors.name">
            <Input
                id="device-name"
                v-model="form.name"
                required
                maxlength="120"
            />
        </FormField>
        <div class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_7rem]">
            <FormField
                label="Address"
                for="device-host"
                hint="A name or an IP address."
                :error="form.errors.host"
            >
                <Input
                    id="device-host"
                    v-model="form.host"
                    required
                    maxlength="253"
                    autocomplete="off"
                />
            </FormField>
            <FormField label="Port" for="device-port" :error="form.errors.port">
                <Input
                    id="device-port"
                    v-model.number="form.port"
                    type="number"
                    min="1"
                    max="65535"
                    required
                />
            </FormField>
        </div>
        <div v-if="signsIn" class="grid gap-4 sm:grid-cols-2">
            <FormField
                label="Username"
                for="device-username"
                hint="Use an account of the device that may only read."
                :error="form.errors.username"
            >
                <Input
                    id="device-username"
                    v-model="form.username"
                    maxlength="255"
                    autocomplete="off"
                />
            </FormField>
            <FormField
                label="Password"
                for="device-password"
                :hint="
                    device?.has_password
                        ? 'Leave it empty to keep the saved password.'
                        : undefined
                "
                :error="form.errors.password"
            >
                <Input
                    id="device-password"
                    v-model="form.password"
                    type="password"
                    maxlength="1024"
                    autocomplete="new-password"
                />
            </FormField>
        </div>
        <div v-if="options.scheme === 'https'" class="grid gap-2">
            <FormField
                label="Key of the device's certificate"
                for="device-key"
                hint="Needed for a certificate the device signed itself. Leave it empty for one from a known authority."
                :error="form.errors.public_key"
            >
                <Input
                    id="device-key"
                    v-model="form.public_key"
                    class="font-mono text-xs"
                    autocomplete="off"
                    spellcheck="false"
                />
            </FormField>
            <Button
                type="button"
                variant="outline"
                size="sm"
                class="justify-self-start"
                :disabled="form.processing || form.host.trim() === ''"
                data-test="ask-certificate"
                @click="askCertificate"
            >
                {{ $t('Get it from the device') }}
            </Button>
            <div
                v-if="found"
                class="grid gap-3 rounded-lg border p-3 text-sm"
                role="status"
            >
                <p>
                    {{
                        $t(
                            'Compare the fingerprint with the one the device shows before you trust it.',
                        )
                    }}
                </p>
                <dl
                    class="grid gap-x-4 gap-y-2 sm:grid-cols-[max-content_minmax(0,1fr)] [&_dd]:wrap-anywhere [&_dt]:text-muted-foreground"
                >
                    <dt>{{ $t('Issued for') }}</dt>
                    <dd>{{ found.subject || '—' }}</dd>
                    <dt>{{ $t('Fingerprint (SHA-256)') }}</dt>
                    <dd>
                        <code class="text-xs">{{ found.fingerprint }}</code>
                    </dd>
                    <template v-if="found.expires_at">
                        <dt>{{ $t('Expires') }}</dt>
                        <dd>{{ formatDateTime(found.expires_at) }}</dd>
                    </template>
                </dl>
                <p v-if="pinned" class="font-medium">
                    {{ $t('This key will be used.') }}
                </p>
                <Button
                    v-else
                    type="button"
                    size="sm"
                    class="justify-self-start"
                    data-test="trust-certificate"
                    @click="trust"
                >
                    {{ $t('Trust this certificate') }}
                </Button>
            </div>
        </div>
        <template v-for="field in options.settings" :key="field.key">
            <label
                v-if="field.type === 'boolean'"
                class="flex items-center gap-2 text-sm"
            >
                <Checkbox
                    :model-value="form.settings[field.key] === true"
                    @update:model-value="
                        (value) => (form.settings[field.key] = value === true)
                    "
                />
                {{ field.label }}
            </label>
            <FormField
                v-else
                :label="field.label"
                :for="`setting-${field.key}`"
                :error="settingError(field.key)"
            >
                <NativeSelect
                    v-if="field.type === 'select'"
                    :id="`setting-${field.key}`"
                    v-model="form.settings[field.key] as string"
                    :options="[
                        ...(field.required ? [] : [{ value: '', label: '—' }]),
                        ...field.options.map((value) => ({
                            value,
                            label: value,
                        })),
                    ]"
                    :required="field.required"
                />
                <Input
                    v-else
                    :id="`setting-${field.key}`"
                    v-model="form.settings[field.key] as string"
                    :type="field.type === 'number' ? 'number' : 'text'"
                    step="any"
                    maxlength="255"
                    :required="field.required"
                />
            </FormField>
        </template>
        <FormField
            label="Node"
            for="device-node"
            hint="Choose the node this device belongs to, if there is one."
            :error="form.errors.node"
        >
            <NativeSelect
                id="device-node"
                v-model="form.node"
                :options="[{ value: '', label: t('None') }, ...options.nodes]"
            />
        </FormField>
        <FormField
            v-if="form.node === ''"
            label="Location"
            for="device-location"
            :error="form.errors.location"
        >
            <NativeSelect
                id="device-location"
                v-model="form.location"
                :options="[
                    { value: '', label: t('None') },
                    ...options.locations,
                ]"
            />
        </FormField>
        <FormField
            label="Responsible"
            for="device-responsible"
            hint="Named on the page of the device and in its notifications."
            :error="form.errors.responsible"
        >
            <NativeSelect
                id="device-responsible"
                v-model="form.responsible"
                :options="[{ value: '', label: t('Nobody') }, ...responsibles]"
            />
        </FormField>
        <label class="flex items-center gap-2 text-sm">
            <Checkbox v-model="form.is_enabled" />
            {{ $t('Read this device') }}
        </label>
    </FormDialog>
</template>

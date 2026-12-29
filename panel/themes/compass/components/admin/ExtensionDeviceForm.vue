<script setup lang="ts">
import {
    useDeviceForm,
    useFormatters,
    type DeviceFormProps,
} from '@proxmotion/theme-sdk';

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
const { formatDateTime } = useFormatters();
</script>

<template>
    <form class="grid gap-3 border-t pt-4" @submit.prevent="submit">
        <h2>{{ $t(device ? 'Edit device' : 'Add device') }}</h2>
        <p>{{ $t('The panel sends requests only to this address.') }}</p>
        <label class="grid gap-1">
            {{ $t('Name') }}
            <input v-model="form.name" required maxlength="120" />
            <span v-if="form.errors.name" role="alert">{{
                form.errors.name
            }}</span>
        </label>
        <label class="grid gap-1">
            {{ $t('Address') }}
            <input
                v-model="form.host"
                required
                maxlength="253"
                autocomplete="off"
            />
            <span v-if="form.errors.host" role="alert">{{
                form.errors.host
            }}</span>
        </label>
        <label class="grid gap-1">
            {{ $t('Port') }}
            <input
                v-model.number="form.port"
                type="number"
                min="1"
                max="65535"
                required
            />
            <span v-if="form.errors.port" role="alert">{{
                form.errors.port
            }}</span>
        </label>
        <template v-if="signsIn">
            <label class="grid gap-1">
                {{ $t('Username') }}
                <input
                    v-model="form.username"
                    maxlength="255"
                    autocomplete="off"
                />
                <span>{{
                    $t('Use an account of the device that may only read.')
                }}</span>
                <span v-if="form.errors.username" role="alert">{{
                    form.errors.username
                }}</span>
            </label>
            <label class="grid gap-1">
                {{ $t('Password') }}
                <input
                    v-model="form.password"
                    type="password"
                    maxlength="1024"
                    autocomplete="new-password"
                />
                <span v-if="device?.has_password">{{
                    $t('Leave it empty to keep the saved password.')
                }}</span>
                <span v-if="form.errors.password" role="alert">{{
                    form.errors.password
                }}</span>
            </label>
        </template>
        <template v-if="options.scheme === 'https'">
            <label class="grid gap-1">
                {{ $t("Key of the device's certificate") }}
                <input
                    v-model="form.public_key"
                    autocomplete="off"
                    spellcheck="false"
                />
                <span>{{
                    $t(
                        'Needed for a certificate the device signed itself. Leave it empty for one from a known authority.',
                    )
                }}</span>
                <span v-if="form.errors.public_key" role="alert">{{
                    form.errors.public_key
                }}</span>
            </label>
            <button
                type="button"
                class="justify-self-start"
                :disabled="form.processing || form.host.trim() === ''"
                @click="askCertificate"
            >
                {{ $t('Get it from the device') }}
            </button>
            <div v-if="found" role="status" class="grid gap-2 wrap-anywhere">
                <p>
                    {{
                        $t(
                            'Compare the fingerprint with the one the device shows before you trust it.',
                        )
                    }}
                </p>
                <p>{{ $t('Issued for') }}: {{ found.subject || '—' }}</p>
                <p>
                    {{ $t('Fingerprint (SHA-256)') }}:
                    <code>{{ found.fingerprint }}</code>
                </p>
                <p v-if="found.expires_at">
                    {{ $t('Expires') }}: {{ formatDateTime(found.expires_at) }}
                </p>
                <p v-if="pinned">{{ $t('This key will be used.') }}</p>
                <button
                    v-else
                    type="button"
                    class="justify-self-start"
                    @click="trust"
                >
                    {{ $t('Trust this certificate') }}
                </button>
            </div>
        </template>
        <template v-for="field in options.settings" :key="field.key">
            <label
                v-if="field.type === 'boolean'"
                class="flex items-center gap-2"
            >
                <input
                    v-model="form.settings[field.key] as boolean"
                    type="checkbox"
                />
                {{ field.label }}
            </label>
            <label v-else class="grid gap-1">
                {{ field.label }}
                <select
                    v-if="field.type === 'select'"
                    v-model="form.settings[field.key]"
                    :required="field.required"
                >
                    <option v-if="!field.required" value="">—</option>
                    <option v-for="value in field.options" :key="value">
                        {{ value }}
                    </option>
                </select>
                <input
                    v-else
                    v-model="form.settings[field.key] as string"
                    :type="field.type === 'number' ? 'number' : 'text'"
                    step="any"
                    maxlength="255"
                    :required="field.required"
                />
                <span v-if="settingError(field.key)" role="alert">{{
                    settingError(field.key)
                }}</span>
            </label>
        </template>
        <label class="grid gap-1">
            {{ $t('Node') }}
            <select v-model="form.node">
                <option value="">{{ $t('None') }}</option>
                <option
                    v-for="node in options.nodes"
                    :key="node.value"
                    :value="node.value"
                >
                    {{ node.label }}
                </option>
            </select>
            <span v-if="form.errors.node" role="alert">{{
                form.errors.node
            }}</span>
        </label>
        <label v-if="form.node === ''" class="grid gap-1">
            {{ $t('Location') }}
            <select v-model="form.location">
                <option value="">{{ $t('None') }}</option>
                <option
                    v-for="location in options.locations"
                    :key="location.value"
                    :value="location.value"
                >
                    {{ location.label }}
                </option>
            </select>
            <span v-if="form.errors.location" role="alert">{{
                form.errors.location
            }}</span>
        </label>
        <label class="grid gap-1">
            {{ $t('Responsible') }}
            <select v-model="form.responsible">
                <option value="">{{ $t('Nobody') }}</option>
                <option
                    v-for="user in responsibles"
                    :key="user.value"
                    :value="user.value"
                >
                    {{ user.label }}
                </option>
            </select>
            <span v-if="form.errors.responsible" role="alert">{{
                form.errors.responsible
            }}</span>
        </label>
        <label class="flex items-center gap-2">
            <input v-model="form.is_enabled" type="checkbox" />
            {{ $t('Read this device') }}
        </label>
        <div class="flex flex-wrap gap-2">
            <button type="submit" :disabled="form.processing">
                {{ $t(device ? 'Save' : 'Add device') }}
            </button>
            <button type="button" @click="emit('close')">
                {{ $t('Cancel') }}
            </button>
        </div>
    </form>
</template>

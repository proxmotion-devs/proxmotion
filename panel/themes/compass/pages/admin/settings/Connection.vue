<script setup lang="ts">
import { useConnection, type ConnectionProps } from '@proxmotion/theme-sdk';
const props = defineProps<ConnectionProps>();
const { form, heading, fields, submit, pending, sendTest, forget } =
    useConnection(props);
</script>
<template>
    <section>
        <h1>{{ $t(heading.title) }}</h1>
        <p>{{ $t(heading.description) }}</p>
        <p v-if="source === 'unreadable'" role="alert">
            {{
                $t(
                    'The saved connection was encrypted with another APP_KEY and cannot be read. The values of .env are used. Enter it again.',
                )
            }}
        </p>
        <p v-else-if="source === 'env'">
            {{
                $t(
                    'These values come from .env. Once saved here, .env is no longer used. Passwords and keys have to be entered again.',
                )
            }}
        </p>
        <form @submit.prevent="submit">
            <label v-for="field in fields" :key="field.key"
                ><span>{{ $t(field.label) }}</span>
                <select
                    v-if="field.type === 'select'"
                    v-model="form[field.key]"
                >
                    <option
                        v-for="option in field.options"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </select>
                <input
                    v-else-if="field.type === 'checkbox'"
                    type="checkbox"
                    :checked="form[field.key] === true"
                    @change="
                        form[field.key] = (
                            $event.target as HTMLInputElement
                        ).checked
                    "
                />
                <textarea
                    v-else-if="field.type === 'textarea'"
                    :value="String(form[field.key])"
                    :placeholder="field.placeholder"
                    autocomplete="off"
                    spellcheck="false"
                    @input="
                        form[field.key] = (
                            $event.target as HTMLTextAreaElement
                        ).value
                    "
                />
                <input
                    v-else
                    v-model="form[field.key]"
                    :type="field.type"
                    :placeholder="field.placeholder"
                    :autocomplete="
                        field.type === 'password' ? 'new-password' : 'off'
                    "
                />
                <small v-if="field.hint">{{ $t(field.hint) }}</small>
                <span v-if="form.errors[field.key]" role="alert">{{
                    form.errors[field.key]
                }}</span></label
            >
            <button :disabled="form.processing">{{ $t('Save') }}</button>
        </form>
        <button :disabled="pending !== null || form.isDirty" @click="sendTest">
            {{
                connection === 'mail'
                    ? $t('Send a test email')
                    : $t('Test the target')
            }}
        </button>
        <button
            v-if="source !== 'env'"
            :disabled="pending !== null"
            @click="forget"
        >
            {{ $t('Use the values of .env again') }}
        </button>
    </section>
</template>

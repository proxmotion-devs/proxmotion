<script setup lang="ts">
import { useConnection, type ConnectionProps } from '@proxmotion/theme-sdk';
const props = defineProps<ConnectionProps>();
const {
    form,
    heading,
    fields,
    isChat,
    toggle,
    submit,
    pending,
    sendTest,
    signIn,
    forget,
} = useConnection(props);
</script>
<template>
    <section>
        <h1>{{ $t(heading.title) }}</h1>
        <p>{{ $t(heading.description) }}</p>
        <p v-if="source === 'unreadable'" role="alert">
            {{
                isChat || google || connection === 'smb'
                    ? $t(
                          'The saved connection was encrypted with another APP_KEY and cannot be read. Nothing is sent. Enter it again.',
                      )
                    : $t(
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
            <fieldset
                v-for="field in fields.filter(
                    ({ type }) => type === 'checkboxes',
                )"
                :key="field.key"
            >
                <legend>{{ $t(field.label) }}</legend>
                <label v-for="option in field.options" :key="option.value">
                    <input
                        type="checkbox"
                        :checked="
                            (form[field.key] as string[]).includes(option.value)
                        "
                        @change="
                            toggle(
                                field.key,
                                option.value,
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    {{ option.label }}
                </label>
                <span v-if="form.errors[field.key]" role="alert">{{
                    form.errors[field.key]
                }}</span>
            </fieldset>
            <label
                v-for="field in fields.filter(
                    ({ type }) => type !== 'checkboxes',
                )"
                :key="field.key"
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
        <div v-if="google">
            <p v-if="google.account">
                {{ $t('Signed in as :account.', { account: google.account }) }}
            </p>
            <p v-if="google.pending">
                {{
                    $t(
                        'Open the page of Google, sign in and enter this code. This page notices it by itself.',
                    )
                }}
                <code>{{ google.pending.code }}</code>
                <a
                    :href="google.pending.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    >{{ $t('Open the page of Google') }}</a
                >
            </p>
            <button
                :disabled="
                    pending !== null || form.isDirty || source !== 'panel'
                "
                @click="signIn"
            >
                {{
                    google.account
                        ? $t('Sign in again')
                        : $t('Sign in to Google')
                }}
            </button>
        </div>
        <button
            :disabled="
                pending !== null ||
                form.isDirty ||
                (isChat && source !== 'panel') ||
                (google !== null && !google.account)
            "
            @click="sendTest"
        >
            {{
                connection === 'mail'
                    ? $t('Send a test email')
                    : isChat
                      ? $t('Send a test message')
                      : $t('Test the target')
            }}
        </button>
        <button
            v-if="source !== 'env' && source !== 'none'"
            :disabled="pending !== null"
            @click="forget"
        >
            {{
                isChat || google || connection === 'smb'
                    ? $t('Remove the connection')
                    : $t('Use the values of .env again')
            }}
        </button>
    </section>
</template>

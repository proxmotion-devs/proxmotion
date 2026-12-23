<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Save } from '@lucide/vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useConnection, type ConnectionProps } from '@proxmotion/theme-sdk';

/** The mail server, a remote target of panel backups (docs/adr/0081) or a chat (docs/adr/0082). */
const props = defineProps<ConnectionProps>();
const {
    form,
    heading,
    back,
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
    <Head :title="heading.title" />
    <form class="flex flex-col gap-6 p-4" @submit.prevent="submit">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                :title="heading.title"
                :description="heading.description"
            />
            <Button variant="outline" as-child>
                <Link :href="back">
                    <ArrowLeft class="h-4 w-4" />
                    {{ $t('Back') }}
                </Link>
            </Button>
        </div>

        <Notice v-if="source === 'unreadable'" tone="warning">
            {{
                isChat || google || connection === 'smb'
                    ? $t(
                          'The saved connection was encrypted with another APP_KEY and cannot be read. Nothing is sent. Enter it again.',
                      )
                    : $t(
                          'The saved connection was encrypted with another APP_KEY and cannot be read. The values of .env are used. Enter it again.',
                      )
            }}
        </Notice>
        <p
            v-else-if="source === 'env'"
            class="text-sm text-muted-foreground"
            data-test="connection-env"
        >
            {{
                $t(
                    'These values come from .env. Once saved here, .env is no longer used. Passwords and keys have to be entered again.',
                )
            }}
        </p>

        <section class="grid gap-4 rounded-xl border p-4 sm:grid-cols-2">
            <template v-for="field in fields" :key="field.key">
                <label
                    v-if="field.type === 'checkbox'"
                    class="flex items-center gap-2 text-sm sm:col-span-2"
                >
                    <Checkbox
                        :model-value="form[field.key] === true"
                        @update:model-value="
                            (value) => (form[field.key] = value === true)
                        "
                    />
                    {{ $t(field.label) }}
                </label>
                <fieldset
                    v-else-if="field.type === 'checkboxes'"
                    class="grid gap-2 sm:col-span-2 sm:grid-cols-2"
                >
                    <legend class="mb-2 text-sm font-medium">
                        {{ $t(field.label) }}
                    </legend>
                    <label
                        v-for="option in field.options"
                        :key="option.value"
                        class="flex items-start gap-2 text-sm"
                    >
                        <Checkbox
                            :model-value="
                                (form[field.key] as string[]).includes(
                                    option.value,
                                )
                            "
                            @update:model-value="
                                (value) =>
                                    toggle(
                                        field.key,
                                        option.value,
                                        value === true,
                                    )
                            "
                        />
                        {{ option.label }}
                    </label>
                    <p
                        v-if="form.errors[field.key]"
                        class="text-sm text-destructive"
                        role="alert"
                    >
                        {{ form.errors[field.key] }}
                    </p>
                </fieldset>
                <FormField
                    v-else
                    :label="field.label"
                    :for="field.key"
                    :hint="field.hint"
                    :error="form.errors[field.key]"
                    :class="{ 'sm:col-span-2': field.type === 'textarea' }"
                >
                    <NativeSelect
                        v-if="field.type === 'select'"
                        :id="field.key"
                        :model-value="String(form[field.key])"
                        :options="field.options ?? []"
                        @update:model-value="
                            (value) => (form[field.key] = String(value))
                        "
                    />
                    <textarea
                        v-else-if="field.type === 'textarea'"
                        :id="field.key"
                        :value="String(form[field.key])"
                        :placeholder="field.placeholder"
                        rows="5"
                        autocomplete="off"
                        spellcheck="false"
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                        @input="
                            form[field.key] = (
                                $event.target as HTMLTextAreaElement
                            ).value
                        "
                    />
                    <Input
                        v-else
                        :id="field.key"
                        :model-value="String(form[field.key])"
                        :type="field.type"
                        :placeholder="field.placeholder"
                        :autocomplete="
                            field.type === 'password' ? 'new-password' : 'off'
                        "
                        @update:model-value="
                            (value) => (form[field.key] = value)
                        "
                    />
                </FormField>
            </template>
        </section>

        <section
            v-if="google"
            class="grid gap-3 rounded-xl border p-4 text-sm"
            data-test="google-account"
        >
            <p v-if="google.account">
                {{ $t('Signed in as :account.', { account: google.account }) }}
            </p>
            <div v-if="google.pending" class="grid gap-2">
                <p>
                    {{
                        $t(
                            'Open the page of Google, sign in and enter this code. This page notices it by itself.',
                        )
                    }}
                </p>
                <div class="flex flex-wrap items-center gap-3">
                    <code class="rounded-md border px-3 py-2 text-lg">{{
                        google.pending.code
                    }}</code>
                    <Button variant="outline" as-child>
                        <a
                            :href="google.pending.url"
                            target="_blank"
                            rel="noopener noreferrer"
                            >{{ $t('Open the page of Google') }}</a
                        >
                    </Button>
                    <Spinner />
                </div>
            </div>
            <div>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="
                        pending !== null || form.isDirty || source !== 'panel'
                    "
                    data-test="google-sign-in"
                    @click="signIn"
                >
                    <Spinner v-if="pending === 'google'" />
                    {{
                        google.account
                            ? $t('Sign in again')
                            : $t('Sign in to Google')
                    }}
                </Button>
            </div>
        </section>

        <div class="flex flex-wrap items-center gap-2">
            <Button type="submit" :disabled="form.processing">
                <Save class="h-4 w-4" />
                {{ $t('Save') }}
            </Button>
            <Button
                type="button"
                variant="outline"
                :disabled="
                    pending !== null ||
                    form.isDirty ||
                    (isChat && source !== 'panel') ||
                    (google !== null && !google.account)
                "
                data-test="connection-test"
                @click="sendTest"
            >
                <Spinner v-if="pending === 'test'" />
                {{
                    connection === 'mail'
                        ? $t('Send a test email')
                        : isChat
                          ? $t('Send a test message')
                          : $t('Test the target')
                }}
            </Button>
            <Button
                v-if="source !== 'env' && source !== 'none'"
                type="button"
                variant="ghost"
                :disabled="pending !== null"
                data-test="connection-forget"
                @click="forget"
            >
                <Spinner v-if="pending === 'forget'" />
                {{
                    isChat || google || connection === 'smb'
                        ? $t('Remove the connection')
                        : $t('Use the values of .env again')
                }}
            </Button>
        </div>
    </form>
</template>

<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ClipboardPaste,
    Keyboard,
    LifeBuoy,
    Maximize,
    RotateCcw,
} from '@lucide/vue';
import BrandMark from '@/components/BrandMark.vue';
import { Button } from '@/components/ui/button';
import { CONSOLE_KEYBOARDS } from '@/lib/keysyms';
import type { Props } from '@/screens/console/Show';
import { useShow } from '@/screens/console/Show';

const props = defineProps<Props>();
const {
    branding,
    supportHref,
    supportTarget,
    screen,
    container,
    state,
    showPaste,
    pasteText,
    typing,
    keyboard,
    inputMessage,
    STATE_LABELS,
    reconnect,
    sendCtrlAltDel,
    typeText,
    sendClipboard,
    toggleFullscreen,
} = useShow(props);
</script>

<template>
    <Head :title="server.hostname ?? $t('Console')" />

    <div ref="container" class="flex h-dvh flex-col bg-black text-white">
        <header
            class="flex flex-wrap items-center gap-2 border-b border-white/10 bg-neutral-900 px-3 py-2"
        >
            <Link
                v-if="backUrl"
                :href="backUrl"
                class="inline-flex items-center gap-1 text-sm text-neutral-300 hover:text-white"
            >
                <ArrowLeft class="h-4 w-4" />
                {{ $t('Back') }}
            </Link>
            <span
                class="inline-flex items-center gap-2 text-sm text-neutral-300"
                data-test="console-brand"
            >
                <BrandMark class="size-6 fill-current text-white" />
                <span class="max-sm:sr-only">{{ branding.name }}</span>
            </span>
            <span
                v-if="server.hostname"
                class="font-mono text-sm font-semibold"
                >{{ server.hostname }}</span
            >
            <span
                class="rounded px-2 py-0.5 text-xs"
                :class="
                    state === 'connected'
                        ? 'bg-emerald-600/30 text-emerald-300'
                        : 'bg-neutral-700 text-neutral-300'
                "
                data-test="console-state"
            >
                {{ $t(STATE_LABELS[state]) }}
            </span>

            <div class="ml-auto flex flex-wrap gap-2">
                <Button
                    v-if="supportHref"
                    as="a"
                    size="sm"
                    variant="secondary"
                    :href="supportHref"
                    :target="supportTarget"
                    rel="noopener noreferrer"
                    data-test="console-support"
                >
                    <LifeBuoy class="h-4 w-4" />
                    {{ $t('Support') }}
                </Button>
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="state !== 'connected'"
                    @click="sendCtrlAltDel"
                >
                    <Keyboard class="h-4 w-4" />
                    Ctrl+Alt+Del
                </Button>
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="state !== 'connected'"
                    @click="showPaste = !showPaste"
                >
                    <ClipboardPaste class="h-4 w-4" />
                    {{ $t('Paste text') }}
                </Button>
                <Button size="sm" variant="secondary" @click="toggleFullscreen">
                    <Maximize class="h-4 w-4" />
                    {{ $t('Full screen') }}
                </Button>
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="state === 'connecting' || state === 'connected'"
                    @click="reconnect"
                >
                    <RotateCcw class="h-4 w-4" />
                    {{ $t('Reconnect') }}
                </Button>
            </div>
        </header>

        <form
            v-if="showPaste"
            class="flex flex-col gap-2 border-b border-white/10 bg-neutral-900 p-3"
            @submit.prevent="typeText"
        >
            <textarea
                v-model="pasteText"
                v-focus
                rows="3"
                class="w-full rounded border border-white/20 bg-black p-2 font-mono text-sm"
                :placeholder="$t('Text to type into the console')"
            />
            <div class="flex flex-wrap items-center gap-2">
                <label class="flex items-center gap-2 text-sm">
                    {{ $t('Guest keyboard') }}
                    <select
                        v-model="keyboard"
                        class="rounded border border-white/20 bg-neutral-900 p-1.5 text-white"
                        :disabled="typing"
                    >
                        <option
                            v-for="option in CONSOLE_KEYBOARDS"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ $t(option.label) }}
                        </option>
                    </select>
                </label>
                <Button
                    size="sm"
                    type="submit"
                    :disabled="
                        typing || pasteText === '' || state !== 'connected'
                    "
                >
                    {{ $t('Type text') }}
                </Button>
                <Button
                    size="sm"
                    type="button"
                    variant="secondary"
                    :disabled="
                        typing || pasteText === '' || state !== 'connected'
                    "
                    @click="sendClipboard"
                >
                    {{ $t('Send to guest clipboard') }}
                </Button>
            </div>
            <p
                v-if="inputMessage"
                role="status"
                class="text-sm text-neutral-200"
            >
                {{ $t(inputMessage) }}
            </p>
        </form>

        <p
            v-if="error"
            class="m-4 rounded border border-red-500/40 bg-red-950 p-3 text-sm text-red-200"
            role="alert"
        >
            {{ error }}
            <template v-if="supportHref">
                <br />
                <a
                    :href="supportHref"
                    :target="supportTarget"
                    rel="noopener noreferrer"
                    class="underline"
                    data-test="console-error-support"
                    >{{
                        branding.support_email && !branding.support_url
                            ? $t('Need help? Write to :email.', {
                                  email: branding.support_email,
                              })
                            : $t('Need help? Contact support.')
                    }}</a
                >
            </template>
        </p>

        <div ref="screen" class="min-h-0 flex-1 overflow-hidden" />
    </div>
</template>

<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Maximize, RotateCcw } from '@lucide/vue';
import BrandMark from '@/components/BrandMark.vue';
import { Button } from '@/components/ui/button';
import type { Props } from '@/screens/console/Terminal';
import { useTerminal } from '@/screens/console/Terminal';

const props = defineProps<Props>();
const {
    screen,
    container,
    state,
    terminalFailure,
    reloading,
    branding,
    stateLabels,
    reconnect,
    toggleFullscreen,
} = useTerminal(props);
</script>

<template>
    <Head
        :title="
            recovery
                ? $t('Recovery console')
                : (server.hostname ?? $t('Console'))
        "
    />
    <div ref="container" class="flex h-dvh flex-col bg-black text-white">
        <header
            class="flex flex-wrap items-center gap-2 border-b border-white/10 bg-neutral-900 px-3 py-2"
        >
            <Link
                :href="backUrl"
                class="inline-flex items-center gap-1 text-sm text-neutral-300 hover:text-white"
            >
                <ArrowLeft class="size-4" />
                {{ $t('Back') }}
            </Link>
            <span
                class="inline-flex items-center gap-2 text-sm text-neutral-300"
            >
                <BrandMark class="size-6 fill-current text-white" />
                <span class="max-sm:sr-only">{{ branding.name }}</span>
            </span>
            <span class="font-mono text-sm font-semibold">{{
                server.hostname
            }}</span>
            <span v-if="recovery" class="text-sm text-neutral-300">{{
                $t('Recovery console')
            }}</span>
            <span
                class="rounded px-2 py-0.5 text-xs"
                :class="
                    state === 'connected'
                        ? 'bg-emerald-600/30 text-emerald-300'
                        : 'bg-neutral-700 text-neutral-300'
                "
                role="status"
            >
                {{ $t(stateLabels[state]) }}
            </span>
            <div class="ml-auto flex flex-wrap gap-2">
                <Button size="sm" variant="secondary" @click="toggleFullscreen">
                    <Maximize class="size-4" />
                    {{ $t('Full screen') }}
                </Button>
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="
                        reloading ||
                        state === 'connecting' ||
                        state === 'connected'
                    "
                    @click="reconnect"
                >
                    <RotateCcw class="size-4" />
                    {{ $t('Reconnect') }}
                </Button>
            </div>
        </header>
        <p
            v-if="error || terminalFailure"
            class="m-4 rounded border border-red-500/40 bg-red-950 p-3 text-sm text-red-200"
            role="alert"
        >
            {{
                error ??
                $t(
                    'The LXC terminal connection failed. Check the console proxy and verify that the Proxmox node accepts console sessions with this API token.',
                )
            }}
        </p>
        <p
            v-if="recovery && state === 'connected'"
            class="border-b border-white/10 px-3 py-2 text-sm text-neutral-300"
        >
            {{
                $t(
                    'Run passwd to choose a new root password. Type exit to close the root shell when finished.',
                )
            }}
        </p>
        <div ref="screen" class="min-h-0 flex-1 overflow-hidden p-2" />
    </div>
</template>

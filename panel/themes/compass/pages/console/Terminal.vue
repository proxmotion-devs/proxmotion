<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { useLxcTerminal, type LxcTerminalProps } from '@proxmotion/theme-sdk';
const props = defineProps<LxcTerminalProps>();
const {
    screen,
    container,
    state,
    stateLabels,
    branding,
    canReconnect,
    reconnect,
    toggleFullscreen,
    terminalFailure,
} = useLxcTerminal(props);
</script>
<template>
    <Head
        :title="
            recovery
                ? $t('Recovery console')
                : (server.hostname ?? $t('Console'))
        "
    />
    <main ref="container" class="workspace">
        <header>
            <Link v-if="backUrl" :href="backUrl">{{ $t('Back') }}</Link>
            <strong>{{ branding.name }}</strong>
            <span v-if="server.hostname">{{ server.hostname }}</span>
            <strong v-if="recovery">{{ $t('Recovery console') }}</strong>
            <output role="status">{{ $t(stateLabels[state]) }}</output>
        </header>
        <p role="alert" v-if="error">{{ error }}</p>
        <p role="alert" v-else-if="terminalFailure">
            {{
                $t(
                    'The LXC terminal connection failed. Check the console proxy and verify that the Proxmox node accepts console sessions with this API token.',
                )
            }}
        </p>
        <p v-if="recovery && state === 'connected'">
            {{
                $t(
                    'Run passwd to choose a new root password. Type exit to close the root shell when finished.',
                )
            }}
        </p>
        <div class="display" ref="screen"></div>

        <footer>
            <button :disabled="!canReconnect" @click="reconnect">
                {{ $t('Reconnect') }}
            </button>
            <button @click="toggleFullscreen">{{ $t('Full screen') }}</button>
        </footer>
    </main>
</template>
<style scoped>
.workspace {
    height: 100dvh;
    display: flex;
    flex-direction: column;
    background: #101820;
    color: #f4f9fc;
}
.display {
    flex: 1;
    min-height: 0;
    overflow: hidden;
    background: black;
}
header,
footer,
form {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 1rem;
    padding: 0.8rem 1rem;
}
output {
    margin-inline-start: auto;
    color: #8fe5dd;
}
button,
a {
    color: inherit;
    text-decoration: underline;
    text-underline-offset: 0.25rem;
}
button:disabled {
    opacity: 0.45;
}
textarea {
    flex: 1;
    background: #253442;
    color: white;
}
p {
    padding: 0.6rem 1rem;
}
</style>

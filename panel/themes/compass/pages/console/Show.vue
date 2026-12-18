<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { useKvmConsole, type KvmConsoleProps } from '@proxmotion/theme-sdk';
const props = defineProps<KvmConsoleProps>();
const {
    screen,
    container,
    state,
    stateLabels,
    branding,
    canReconnect,
    reconnect,
    toggleFullscreen,
    supportHref,
    supportTarget,
    sendCtrlAltDel,
    showPaste,
    pasteText,
    typing,
    keyboard,
    keyboards,
    inputMessage,
    sendClipboard,
    typeText,
} = useKvmConsole(props);
</script>
<template>
    <Head :title="server.hostname ?? $t('Console')" />
    <main ref="container" class="workspace">
        <header>
            <Link v-if="backUrl" :href="backUrl">{{ $t('Back') }}</Link>
            <strong>{{ branding.name }}</strong>
            <span v-if="server.hostname">{{ server.hostname }}</span>
            <a
                v-if="supportHref"
                :href="supportHref"
                :target="supportTarget"
                rel="noopener noreferrer"
                >{{ $t('Support') }}</a
            >
            <output role="status">{{ $t(stateLabels[state]) }}</output>
        </header>
        <p role="alert" v-if="error">{{ error }}</p>

        <div class="display" ref="screen"></div>
        <form
            v-if="showPaste && state === 'connected'"
            @submit.prevent="typeText"
        >
            <textarea
                v-model="pasteText"
                :disabled="typing"
                :aria-label="$t('Text to type into the console')"
            />
            <label
                >{{ $t('Guest keyboard')
                }}<select v-model="keyboard" :disabled="typing">
                    <option
                        v-for="item in keyboards"
                        :key="item.value"
                        :value="item.value"
                    >
                        {{ $t(item.label) }}
                    </option>
                </select></label
            >
            <button
                type="button"
                :disabled="typing || !pasteText"
                @click="sendClipboard"
            >
                {{ $t('Send to guest clipboard') }}
            </button>
            <p v-if="inputMessage" role="status">{{ $t(inputMessage) }}</p>
            <button :disabled="typing || !pasteText">
                {{ $t('Type text') }}
            </button>
        </form>
        <footer>
            <button :disabled="state !== 'connected'" @click="sendCtrlAltDel">
                Ctrl+Alt+Del
            </button>
            <button
                :disabled="state !== 'connected' || typing"
                @click="showPaste = !showPaste"
            >
                {{ $t('Paste text') }}
            </button>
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

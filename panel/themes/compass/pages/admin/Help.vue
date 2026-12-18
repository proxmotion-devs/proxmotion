<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    useHelp,
    useSetupSteps,
    useTemplateGuide,
    screenLinks,
    type HelpProps,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: { breadcrumbs: [{ title: 'Help', href: screenLinks.help() }] },
});
const props = defineProps<HelpProps>();
const { topics, questionsFor } = useHelp();
const steps = useSetupSteps(props);
const { tabs, ways, active, windowsWay } = useTemplateGuide();
const intro: Record<string, string> = {
    macos: "No. Apple's licence allows macOS virtual machines only on Apple hardware, and Proxmox nodes are not Apple machines. The panel therefore supports Linux, Windows and FreeBSD templates only.",
    linux: 'Knowing what happens to a template explains every rule below. When the panel creates a server, it:',
    windows:
        'For Windows Server 2016, 2019, 2022 and 2025 and for Windows 10 and 11. The steps are the same for every version; where a version differs, the step says so.',
    freebsd:
        'For FreeBSD 14 and 15 on amd64 with a UFS root file system. Select FreeBSD as the kernel family to use its default scripts for additional addresses, disk growth and hostname changes. This guide follows the documented behaviour of FreeBSD, cloud-init and Proxmox and has not been tried on a real server yet.',
};
</script>
<template>
    <Head title="Help" />
    <main class="compass-panel space-y-6">
        <h1>{{ $t('Help') }}</h1>
        <a v-if="docsUrl" :href="docsUrl" rel="noopener noreferrer">{{
            docsUrl
        }}</a>
        <nav class="flex flex-wrap gap-3">
            <a v-for="[id, title] in topics" :key="id" :href="'#' + id">{{
                $t(title)
            }}</a>
        </nav>
        <section
            v-for="[id, title] in topics"
            :key="id"
            :id="id"
            class="space-y-3"
        >
            <h2>{{ $t(title) }}</h2>
            <template v-if="id === 'getting-started'"
                ><ol>
                    <li v-for="step in steps" :key="step.title">
                        <Link :href="step.href"
                            >{{ step.done ? '✓' : '○' }}
                            {{ $t(step.title) }}</Link
                        >
                        · {{ $t(step.detail) }}
                    </li>
                </ol>
                <Link :href="screenLinks.createServer()">{{
                    $t('New server')
                }}</Link></template
            >
            <div id="template-guide" v-if="id === 'os-templates'">
                <button
                    v-for="tab in tabs"
                    :id="'template-guide-' + tab.os"
                    :key="tab.os"
                    :aria-pressed="active === tab.os"
                    @click="active = tab.os"
                >
                    {{ tab.label }}
                </button>
                <p v-if="intro[active]">{{ $t(intro[active]) }}</p>
                <template v-if="active === 'windows'"
                    ><button
                        v-for="w in ways"
                        :id="'template-guide-windows-' + w.way"
                        :key="w.way"
                        :aria-pressed="windowsWay === w.way"
                        @click="windowsWay = w.way"
                    >
                        {{ $t(w.label) }}
                    </button></template
                >
            </div>
            <article v-for="q in questionsFor(id)" :key="q.id" :id="q.id">
                <h3>{{ $t(q.title) }}</h3>
                <p v-for="item in q.items" :key="item">{{ $t(item) }}</p>
                <Link v-if="q.href && q.label" :href="q.href">{{
                    $t(q.label)
                }}</Link>
            </article>
        </section>
    </main>
</template>

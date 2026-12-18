<script setup lang="ts">
import { screenLinks, type HelpProps, useHelp } from '@proxmotion/theme-sdk';
import { Head, Link } from '@inertiajs/vue3';
import { BookOpen } from '@lucide/vue';
import HelpQuestion from '@/components/admin/HelpQuestion.vue';
import SetupSteps from '@/components/admin/SetupSteps.vue';
import TemplateGuide from '@/components/admin/TemplateGuide.vue';
import Heading from '@/components/Heading.vue';

/**
 * Help: questions and answers for the pages administrators ask about most.
 * The OS template answers follow docs/guides/iso-templates.md; keep them in
 * step with it.
 */
defineOptions({
    layout: { breadcrumbs: [{ title: 'Help', href: screenLinks.help() }] },
});

defineProps<HelpProps>();
const { topics, questionsFor } = useHelp();
</script>

<template>
    <Head title="Help" />

    <div class="flex max-w-4xl flex-col gap-8 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Help"
                description="Questions and answers about setting up the panel. Click a question to open it."
            />
            <a
                v-if="docsUrl"
                :href="docsUrl"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex items-center gap-1 text-sm text-guide-link hover:underline"
                data-test="docs-link"
            >
                <BookOpen class="h-4 w-4" />
                {{ $t('Full guides') }}
            </a>
        </div>

        <nav class="flex flex-wrap gap-2 text-sm">
            <a
                v-for="[id, label] in topics"
                :key="id"
                :href="`#${id}`"
                class="rounded-md border px-3 py-1 hover:bg-muted"
            >
                {{ $t(label) }}
            </a>
        </nav>

        <!-- Getting started -->
        <section id="getting-started" class="flex scroll-mt-4 flex-col gap-3">
            <Heading
                variant="small"
                title="Getting started"
                description="Set the panel up in this order. Steps that are done are ticked."
            />
            <SetupSteps :setup="setup" />
            <p class="text-sm text-muted-foreground">
                {{
                    $t(
                        'Then create a test server yourself before customers order:',
                    )
                }}
                <Link :href="screenLinks.createServer()" class="underline">{{
                    $t('New server')
                }}</Link>
            </p>
        </section>

        <!-- OS templates: building one by hand from an ISO -->
        <section id="os-templates" class="flex scroll-mt-4 flex-col gap-3">
            <Heading
                variant="small"
                title="OS templates"
                description="Servers are clones of a Proxmox VM template: full copies, or linked clones when the OS template asks for them. You build each template once, from the installer ISO of the operating system, in the Proxmox web interface."
            />

            <TemplateGuide />

            <HelpQuestion
                v-for="q in questionsFor('os-templates')"
                :key="q.id"
                :id="q.id"
                :title="q.title"
                ><template v-if="q.kind === 'p'"
                    ><p v-for="item in q.items" :key="item">
                        {{ $t(item) }}
                    </p></template
                ><component v-else :is="q.kind"
                    ><li v-for="item in q.items" :key="item">
                        {{ $t(item) }}
                    </li></component
                ><Link
                    v-if="q.href && q.label"
                    :href="q.href"
                    class="self-start underline"
                    >{{ $t(q.label) }}</Link
                ></HelpQuestion
            >
        </section>

        <!-- Apps -->
        <section id="apps" class="flex scroll-mt-4 flex-col gap-3">
            <Heading
                variant="small"
                title="Apps"
                description="Apps are installed inside customers' servers through the guest agent, at order time or later from the billing system's client area."
            />

            <HelpQuestion
                v-for="q in questionsFor('apps')"
                :key="q.id"
                :id="q.id"
                :title="q.title"
                ><template v-if="q.kind === 'p'"
                    ><p v-for="item in q.items" :key="item">
                        {{ $t(item) }}
                    </p></template
                ><component v-else :is="q.kind"
                    ><li v-for="item in q.items" :key="item">
                        {{ $t(item) }}
                    </li></component
                ><Link
                    v-if="q.href && q.label"
                    :href="q.href"
                    class="self-start underline"
                    >{{ $t(q.label) }}</Link
                ></HelpQuestion
            >
        </section>

        <!-- Billing -->
        <section id="billing" class="flex scroll-mt-4 flex-col gap-3">
            <Heading
                variant="small"
                title="Billing systems"
                description="Customers never log in to the panel. Their billing system creates and manages servers through the API."
            />

            <HelpQuestion
                v-for="q in questionsFor('billing')"
                :key="q.id"
                :id="q.id"
                :title="q.title"
                ><template v-if="q.kind === 'p'"
                    ><p v-for="item in q.items" :key="item">
                        {{ $t(item) }}
                    </p></template
                ><component v-else :is="q.kind"
                    ><li v-for="item in q.items" :key="item">
                        {{ $t(item) }}
                    </li></component
                ><Link
                    v-if="q.href && q.label"
                    :href="q.href"
                    class="self-start underline"
                    >{{ $t(q.label) }}</Link
                ></HelpQuestion
            >
        </section>

        <!-- Troubleshooting -->
        <section id="troubleshooting" class="flex scroll-mt-4 flex-col gap-3">
            <Heading variant="small" title="Troubleshooting" />

            <HelpQuestion
                v-for="q in questionsFor('troubleshooting')"
                :key="q.id"
                :id="q.id"
                :title="q.title"
                ><template v-if="q.kind === 'p'"
                    ><p v-for="item in q.items" :key="item">
                        {{ $t(item) }}
                    </p></template
                ><component v-else :is="q.kind"
                    ><li v-for="item in q.items" :key="item">
                        {{ $t(item) }}
                    </li></component
                ><Link
                    v-if="q.href && q.label"
                    :href="q.href"
                    class="self-start underline"
                    >{{ $t(q.label) }}</Link
                ></HelpQuestion
            >
        </section>
    </div>
</template>

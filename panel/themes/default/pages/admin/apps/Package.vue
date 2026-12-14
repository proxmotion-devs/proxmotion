<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { PackageCheck } from '@lucide/vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { index as appsIndex } from '@/routes/admin/apps';
import type { Props } from '@/screens/admin/apps/Package';
import { usePackage } from '@/screens/admin/apps/Package';

/**
 * An uploaded .proxapp package before it is installed (docs/adr/0042): what it is,
 * what installing it would do, and its changes against the installed version.
 */
defineOptions({
    layout: { breadcrumbs: [{ title: 'Apps', href: appsIndex() }] },
});

const props = defineProps<Props>();
const { description, statuses, explanations, installing, install, lineClass } =
    usePackage(props);
</script>

<template>
    <Head title="Install package" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Install package"
                description="Look at what the package changes before you install it."
            />
            <div class="flex gap-2">
                <Button variant="outline" as-child>
                    <Link :href="appsIndex()">{{ $t('Cancel') }}</Link>
                </Button>
                <Button
                    v-if="statuses[status].installable"
                    :disabled="installing"
                    data-test="install-package"
                    @click="install"
                >
                    <PackageCheck class="h-4 w-4" />
                    {{ $t('Install') }}
                </Button>
            </div>
        </div>

        <div class="rounded-xl border p-4 text-sm">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-base font-medium">{{ package.name }}</span>
                <span class="text-muted-foreground">{{ package.version }}</span>
                <StatusBadge
                    :tone="statuses[status].tone"
                    :label="statuses[status].label"
                    data-test="package-status"
                />
            </div>
            <p class="mt-1 text-xs text-muted-foreground">
                {{ package.slug }} · {{ package.category }} ·
                {{ package.platform }}
            </p>
            <p class="mt-3">{{ description }}</p>
            <p
                class="mt-3 text-muted-foreground"
                data-test="package-explanation"
            >
                {{ $t(explanations[status]) }}
            </p>
            <p v-if="current" class="mt-1 text-xs text-muted-foreground">
                {{ $t('Installed version: :version', { version: current }) }}
            </p>
            <p class="mt-3 text-xs text-muted-foreground">
                {{ $t('Files: :files', { files: package.files.join(', ') }) }}
            </p>
        </div>

        <div class="flex flex-col gap-2">
            <p class="text-sm font-medium">{{ $t('Changes') }}</p>
            <pre
                v-if="diff !== ''"
                class="max-h-[40rem] overflow-auto rounded-lg border bg-muted/30 p-3 font-mono text-xs"
                data-test="package-diff"
            ><template v-for="(line, number) in diff.split('\n')" :key="number"><span :class="lineClass(line)">{{ line }}</span>
</template></pre>
            <p v-else class="text-sm text-muted-foreground">
                {{ $t('No changes.') }}
            </p>
        </div>
    </div>
</template>

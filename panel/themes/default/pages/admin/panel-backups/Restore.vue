<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { RotateCcw } from '@lucide/vue';
import FormField from '@/components/admin/FormField.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import {
    screenLinks,
    useFormatters,
    usePanelBackupRestore,
    type PanelBackupRestoreProps as Props,
} from '@proxmotion/theme-sdk';

/**
 * What a restore of a panel backup brings back, and its confirmation
 * (docs/adr/0068 §6): the panel's name typed again, after the password.
 */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Panel backups', href: screenLinks.panelBackups() },
            { title: 'Restore', href: '' },
        ],
    },
});
const props = defineProps<Props>();
const { form, allowed, canConfirm, submit } = usePanelBackupRestore(props);
const { formatNumber, formatDateTime } = useFormatters();
</script>

<template>
    <Head title="Restore the panel" />
    <main class="mx-auto flex w-full max-w-4xl flex-col gap-6 p-4 md:p-6">
        <Heading
            title="Restore the panel"
            description="Every record of the panel, its branding and theme packages are replaced with the backup. Changes made since it was taken are lost. Nothing changes on Proxmox."
        />

        <Notice v-if="error" tone="danger" data-test="panel-restore-error">
            {{ $t(error.key, error.replace) }}
        </Notice>

        <section
            v-if="preview"
            class="grid gap-4 rounded-xl border bg-card p-5 text-card-foreground sm:grid-cols-3"
            data-test="panel-restore-preview"
        >
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Taken') }}
                </p>
                <p class="mt-1 text-sm font-medium">
                    {{ formatDateTime(preview.created_at) }}
                </p>
                <p class="text-xs text-muted-foreground">
                    {{ backup.file }}
                </p>
            </div>
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('Panel version') }}
                </p>
                <p class="mt-1 font-mono text-sm font-medium">
                    {{ preview.panel_version }}
                </p>
                <StatusBadge
                    class="mt-1"
                    :tone="preview.compatible ? 'success' : 'danger'"
                    :label="
                        preview.compatible
                            ? 'Same database schema'
                            : 'Another database schema'
                    "
                />
            </div>
            <div>
                <p class="text-sm text-muted-foreground">APP_KEY</p>
                <StatusBadge
                    class="mt-1"
                    :tone="preview.app_key_matches ? 'success' : 'danger'"
                    :label="
                        preview.app_key_matches
                            ? 'Matches this panel'
                            : 'Differs from this panel'
                    "
                />
            </div>
            <p class="text-sm sm:col-span-3">
                {{
                    $t(':rows rows in :tables tables, :files files', {
                        rows: formatNumber(preview.rows),
                        tables: String(preview.tables.length),
                        files: String(preview.files),
                    })
                }}
            </p>
            <details class="text-sm sm:col-span-3">
                <summary class="cursor-pointer">
                    {{ $t('Tables') }}
                </summary>
                <ul class="mt-2 grid gap-x-6 font-mono text-xs sm:grid-cols-3">
                    <li
                        v-for="item in preview.tables"
                        :key="item.table"
                        class="flex justify-between gap-2"
                    >
                        <span>{{ item.table }}</span>
                        <span>{{ formatNumber(item.rows) }}</span>
                    </li>
                </ul>
            </details>
        </section>

        <Notice
            v-if="preview && !preview.compatible"
            tone="danger"
            data-test="panel-restore-schema"
        >
            {{
                $t(
                    'This backup comes from another database schema (:version). Install Proxmotion :version and restore it there from the command line.',
                    { version: preview.schema_version },
                )
            }}
        </Notice>
        <Notice
            v-else-if="preview && !preview.app_key_matches"
            tone="danger"
            data-test="panel-restore-app-key"
        >
            {{
                $t(
                    'This backup was taken with another APP_KEY: encrypted values in it could not be read. Restore it with the APP_KEY it was taken with.',
                )
            }}
        </Notice>

        <form
            v-if="allowed"
            class="flex flex-col gap-4 rounded-xl border border-destructive/40 p-5"
            data-test="panel-restore-form"
            @submit.prevent="submit"
        >
            <p class="text-sm">
                {{
                    $t(
                        'The current state is backed up first. The panel is in maintenance mode while the restore runs, usually for a few minutes.',
                    )
                }}
            </p>
            <p class="text-sm">
                {{ $t('Type :name to confirm.', { name: confirmation }) }}
            </p>
            <FormField
                label="Panel name"
                for="confirm"
                :error="form.errors.confirm"
            >
                <Input
                    id="confirm"
                    v-model="form.confirm"
                    autocomplete="off"
                    :placeholder="confirmation"
                />
            </FormField>
            <div class="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    variant="destructive"
                    :disabled="!canConfirm"
                    data-test="panel-restore-submit"
                >
                    <Spinner v-if="form.processing" />
                    <RotateCcw v-else />
                    {{ $t('Restore the panel') }}
                </Button>
                <Button variant="outline" as-child>
                    <Link :href="screenLinks.panelBackups()">{{
                        $t('Cancel')
                    }}</Link>
                </Button>
            </div>
        </form>
    </main>
</template>

<script setup lang="ts">
import { Download } from '@lucide/vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useAppLog, type AppLogProps } from '@proxmotion/theme-sdk';
const props = defineProps<AppLogProps>();
const open = defineModel<boolean>('open', { required: true });
const {
    selected,
    text,
    live,
    step,
    progress,
    loading,
    failed,
    view,
    download,
    formatPercent,
} = useAppLog(props, open);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="flex max-h-[90vh] flex-col gap-4 sm:max-w-4xl">
            <DialogHeader>
                <DialogTitle>{{ heading }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'What the script printed inside the server. Passwords the app was given or reported are masked.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <div class="flex flex-wrap items-center gap-3 text-sm">
                <NativeSelect
                    v-if="logs.length > 1"
                    id="app_log"
                    v-model="selected"
                    class="w-auto"
                    :options="logs"
                />
                <span
                    v-if="live"
                    class="flex items-center gap-2 text-muted-foreground"
                    data-test="app-log-live"
                >
                    <Spinner />
                    {{ $t('Live') }} · {{ formatPercent(progress)
                    }}<template v-if="step"> · {{ step }}</template>
                </span>
                <span
                    v-if="failed"
                    class="text-status-danger-text"
                    role="alert"
                >
                    {{ $t('The log could not be loaded. Trying again…') }}
                </span>
                <Button
                    variant="outline"
                    size="sm"
                    class="ml-auto"
                    :disabled="text === ''"
                    @click="download"
                >
                    <Download class="h-4 w-4" />
                    {{ $t('Download') }}
                </Button>
            </div>

            <pre
                ref="view"
                class="min-h-64 flex-1 overflow-auto rounded-lg bg-muted p-3 font-mono text-xs leading-relaxed break-words whitespace-pre-wrap"
                data-test="app-log-text"
                >{{
                    text ||
                    (loading
                        ? $t('Loading…')
                        : $t('Nothing has been printed yet.'))
                }}</pre>
        </DialogContent>
    </Dialog>
</template>

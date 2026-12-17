<script setup lang="ts">
import { Download } from '@lucide/vue';
import CopyButton from '@/components/admin/CopyButton.vue';
import { Button } from '@/components/ui/button';
import { useAppOutputs, type AppOutputsProps } from '@proxmotion/theme-sdk';
defineProps<AppOutputsProps>();

const { text, fileHref, formatDateTime } = useAppOutputs();
</script>

<template>
    <div class="flex flex-col gap-4" data-test="app-outputs">
        <template
            v-for="group in [
                { key: 'install', title: null, outputs: revealed.outputs },
                ...revealed.runs.map((run) => ({
                    key: run.uuid,
                    title: `${text(run.action, '')} · ${formatDateTime(run.created_at)}`,
                    outputs: run.outputs,
                })),
            ]"
            :key="group.key"
        >
            <div v-if="group.outputs.length" class="flex flex-col gap-2">
                <div
                    v-if="group.title"
                    class="text-xs font-medium text-muted-foreground"
                >
                    {{ group.title }}
                </div>
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div v-for="output in group.outputs" :key="output.key">
                        <dt class="text-xs text-muted-foreground">
                            {{ text(output.label, output.key) }}
                        </dt>
                        <dd v-if="output.content_base64 !== null" class="mt-1">
                            <Button variant="outline" size="sm" as-child>
                                <a
                                    :href="fileHref(output.content_base64)"
                                    :download="output.filename ?? output.key"
                                >
                                    <Download class="h-4 w-4" />
                                    {{ output.filename ?? output.key }}
                                </a>
                            </Button>
                        </dd>
                        <dd v-else class="mt-1 flex items-start gap-1">
                            <span
                                class="min-w-0 flex-1 font-mono text-xs break-all whitespace-pre-wrap select-all"
                                >{{ output.value }}</span
                            >
                            <CopyButton
                                v-if="output.value"
                                :value="output.value"
                                label="Copy value"
                            />
                        </dd>
                    </div>
                </dl>
            </div>
        </template>
        <p
            v-if="
                revealed.outputs.length === 0 &&
                revealed.runs.every((run) => run.outputs.length === 0)
            "
            class="text-sm text-muted-foreground"
        >
            {{ $t('The app has not reported anything to show.') }}
        </p>
    </div>
</template>

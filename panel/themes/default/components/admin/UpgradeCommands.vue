<script setup lang="ts">
import CopyButton from '@/components/admin/CopyButton.vue';

defineProps<{ lines: string[]; setup?: boolean }>();
</script>

<template>
    <ol class="space-y-2" :class="{ 'list-decimal pl-5': setup }">
        <li v-for="(line, index) in lines" :key="line">
            <p
                v-if="setup && index === 0 && lines.length > 1"
                class="mb-1 text-sm"
            >
                {{ $t('Add this line to .env') }}
            </p>
            <div
                class="flex items-center justify-between gap-2 rounded-md bg-muted px-3 py-1"
            >
                <code
                    class="text-xs leading-relaxed wrap-anywhere select-all"
                    >{{ line }}</code
                >
                <CopyButton :value="line" label="Copy command" />
            </div>
        </li>
    </ol>
</template>

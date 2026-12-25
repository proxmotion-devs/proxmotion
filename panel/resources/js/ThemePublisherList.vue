<script setup lang="ts">
import { Button } from '@/components/ui/button';
import type { Publisher } from '@/screens/admin/Themes';

defineProps<{ publishers?: Publisher[]; processing: boolean }>();
defineEmits<{
    change: [action: 'revoke-publisher' | 'restore-publisher', id: string];
}>();
</script>

<template>
    <section v-if="publishers?.length" class="space-y-3">
        <h2 class="text-lg font-semibold">{{ $t('Theme publishers') }}</h2>
        <div
            v-for="publisher in publishers"
            :key="publisher.id"
            class="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3"
        >
            <div class="min-w-0">
                <p>{{ publisher.id }}</p>
                <code class="text-xs break-all"
                    >SHA-256 {{ publisher.fingerprint }}</code
                >
            </div>
            <Button
                variant="outline"
                :disabled="processing"
                @click="
                    $emit(
                        'change',
                        publisher.enabled
                            ? 'revoke-publisher'
                            : 'restore-publisher',
                        publisher.id,
                    )
                "
            >
                {{
                    $t(
                        publisher.enabled
                            ? 'Revoke publisher trust'
                            : 'Restore publisher trust',
                    )
                }}
            </Button>
        </div>
    </section>
</template>

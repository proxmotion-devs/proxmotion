<script setup lang="ts">
import { useMaintenanceBanner } from '@proxmotion/theme-sdk';
import Notice from '@/components/admin/Notice.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

const { active, canManage, duration, end, pending } = useMaintenanceBanner();
</script>

<template>
    <Notice v-if="active" class="mx-4 mt-4" role="status">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <strong>{{ $t('Customer maintenance is active') }}</strong>
                <p>{{ duration }}</p>
            </div>
            <Button
                v-if="canManage"
                size="sm"
                variant="outline"
                :disabled="!!pending"
                @click="end"
            >
                <Spinner v-if="pending" />
                {{ $t('End maintenance') }}
            </Button>
        </div>
    </Notice>
</template>

<script setup lang="ts">
import { Pencil } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useServerRdns, type ServerRdnsProps } from '@proxmotion/theme-sdk';
const props = defineProps<ServerRdnsProps>();
const { open, form, openDialog, submit } = useServerRdns(props);
</script>

<template>
    <Button
        variant="ghost"
        size="sm"
        :disabled="disabled"
        :aria-label="$t('Edit reverse DNS of :address', { address })"
        :title="$t('Edit reverse DNS of :address', { address })"
        @click="openDialog"
    >
        <Pencil class="h-3.5 w-3.5" />
        {{ $t('Reverse DNS') }}
    </Button>

    <FormDialog
        v-model:open="open"
        title="Reverse DNS"
        description="The hostname this address points back to (PTR record), e.g. mail.example.com. Leave empty to remove it."
        :processing="form.processing"
        @submit="submit"
    >
        <p class="font-mono text-sm">{{ address }}</p>
        <FormField
            label="Hostname"
            for="hostname"
            :error="form.errors.hostname || form.errors.address"
        >
            <Input
                id="hostname"
                v-model="form.hostname"
                class="font-mono"
                placeholder="mail.example.com"
                autocomplete="off"
            />
        </FormField>
    </FormDialog>
</template>

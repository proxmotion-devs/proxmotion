<script setup lang="ts">
import { Tag } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    useServerHostname,
    type ServerHostnameProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerHostnameProps>();
const { open, form, openDialog, submit } = useServerHostname(props);
</script>

<template>
    <Button
        variant="outline"
        size="sm"
        :disabled="disabled"
        @click="openDialog"
    >
        <Tag class="h-4 w-4" />
        {{ $t('Change hostname') }}
    </Button>

    <FormDialog
        v-model:open="open"
        title="Change hostname"
        description="The name changes in the panel at once and inside the server through the guest agent. Reverse DNS records that equal the old name follow it. The Proxmox VM keeps its name until a reinstall."
        submit-label="Change"
        :processing="form.processing"
        @submit="submit"
    >
        <FormField
            label="Hostname"
            for="new_hostname"
            :error="form.errors.hostname"
        >
            <Input
                id="new_hostname"
                v-model="form.hostname"
                class="font-mono"
                autocomplete="off"
                required
                placeholder="web1.example.com"
            />
        </FormField>

        <template v-if="platform === 'windows'">
            <p class="text-sm text-muted-foreground">
                {{
                    $t(
                        'Windows uses the new name after a restart, and only its first part (at most 15 characters).',
                    )
                }}
            </p>
            <Label class="flex items-center gap-3 font-normal">
                <Checkbox v-model="form.reboot" />
                {{ $t('Restart the server now') }}
            </Label>
        </template>
    </FormDialog>
</template>

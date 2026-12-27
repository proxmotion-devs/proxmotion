<script setup lang="ts">
import type { Component } from 'vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import Notice from '@/components/admin/Notice.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    useServerConfirmation,
    type ServerConfirmationProps,
} from '@proxmotion/theme-sdk';
defineOptions({ inheritAttrs: false });
const props = defineProps<
    ServerConfirmationProps & {
        title: string;
        label: string;
        submitLabel: string;
        icon?: Component;
        destructive?: boolean;
    }
>();
const {
    form,
    inputId,
    canWriteOff,
    error,
    open,
    openDialog,
    confirm,
    canConfirm,
} = useServerConfirmation(props);
</script>
<template>
    <Button
        variant="outline"
        size="sm"
        :class="
            destructive
                ? 'text-destructive hover:bg-destructive/10 hover:text-destructive'
                : undefined
        "
        :disabled="disabled"
        v-bind="$attrs"
        @click="openDialog"
    >
        <component :is="icon" v-if="icon" class="h-4 w-4" />
        {{ $t(label) }}
    </Button>

    <FormDialog
        v-model:open="open"
        :title="title"
        :description="description"
        :submit-label="submitLabel"
        :processing="form.processing"
        :destructive="destructive"
        :submit-disabled="!canConfirm"
        @submit="confirm"
    >
        <Notice v-if="canWriteOff">
            <p>
                {{
                    $t(
                        'Its node cannot be reached. Tick this only if the machine will never run again: its IP addresses become free for other servers, and backups on it are lost.',
                    )
                }}
            </p>
            <Label class="mt-3 flex items-center gap-3 font-normal">
                <Checkbox v-model="form.node_gone" data-test="node-gone" />
                {{
                    $t(
                        'It is gone for good: delete the server from the panel only',
                    )
                }}
            </Label>
        </Notice>
        <HostnameConfirmField
            :id="inputId"
            v-model="form.confirm_hostname"
            :hostname="hostname"
            :error="form.errors.confirm_hostname || error || undefined"
        />
    </FormDialog>
</template>

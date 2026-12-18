<script setup lang="ts">
import { RefreshCw } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import {
    useContainerReinstall,
    type ContainerReinstallProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ContainerReinstallProps>();
const { open, form, options, matches, openDialog, submit } =
    useContainerReinstall(props);
</script>

<template>
    <Button
        variant="outline"
        size="sm"
        :disabled="disabled"
        @click="openDialog"
    >
        <RefreshCw class="size-4" />
        {{ $t('Reinstall') }}
    </Button>
    <FormDialog
        v-model:open="open"
        title="Reinstall this container?"
        description="Reinstall wipes the root filesystem and generates a new root password. The container ID and IP addresses are kept."
        submit-label="Reinstall"
        :processing="form.processing"
        :submit-disabled="!matches"
        destructive
        @submit="submit"
    >
        <FormField
            label="LXC template"
            for="reinstall-lxc-template"
            :error="form.errors.lxc_template"
        >
            <NativeSelect
                id="reinstall-lxc-template"
                v-model="form.lxc_template"
                :options="options"
            />
        </FormField>
        <HostnameConfirmField
            id="reinstall-lxc-hostname"
            v-model="form.confirm_hostname"
            :hostname="hostname"
            :error="form.errors.confirm_hostname"
        />
    </FormDialog>
</template>

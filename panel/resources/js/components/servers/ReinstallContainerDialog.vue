<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { RefreshCw } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { reinstallContainer } from '@/routes/admin/servers';
import type { Option } from '@/types/admin';

const props = defineProps<{
    server: string;
    hostname: string;
    templates: Option[];
    disabled: boolean;
}>();

const open = ref(false);
const form = useForm({
    confirm_hostname: '',
    lxc_template: '' as string | null,
});
const options = computed(() => [
    { value: '', label: trans('Use the current archive') },
    ...props.templates,
]);
const matches = computed(
    () =>
        form.confirm_hostname.trim().toLowerCase() ===
        props.hostname.toLowerCase(),
);

function openDialog() {
    form.reset();
    form.clearErrors();
    open.value = true;
}

function submit() {
    if (matches.value) {
        form.submit(reinstallContainer(props.server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    }
}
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

<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { HardDrive } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import { Button } from '@/components/ui/button';
import { formatBytes } from '@/lib/format';
import type { DiskMoveOptions } from '@/types/admin';
import type { RouteDefinition } from '@/wayfinder';

/**
 * Move the server's disk to another storage of its node (DiskMover): live
 * while it runs, the old disk deleted once the copy is in use.
 */
const props = defineProps<{
    action: RouteDefinition<'post'>;
    options: DiskMoveOptions;
    disabled?: boolean;
}>();

const open = ref(false);
const form = useForm({ storage: null as number | null });

const storageOptions = computed(() =>
    props.options.targets.map((storage) => ({
        value: storage.id,
        label: `${storage.name} (${storage.type}) · ${
            storage.free_bytes === null
                ? trans('free room unknown')
                : trans(':size free', { size: formatBytes(storage.free_bytes) })
        }${storage.fits ? '' : ` — ${trans('too little room')}`}`,
        disabled: !storage.fits,
    })),
);

const show = () => {
    form.reset();
    form.clearErrors();
    open.value = true;
};

const submit = () =>
    form.submit(props.action, {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    });
</script>

<template>
    <Button
        variant="outline"
        :disabled="disabled || options.unavailable !== null"
        data-test="disk-move-open"
        @click="show"
    >
        <HardDrive class="size-4" />
        {{ $t('Move disk') }}
    </Button>
    <p
        v-if="options.unavailable"
        class="w-full text-xs text-muted-foreground"
        data-test="disk-move-unavailable"
    >
        {{ options.unavailable }}
    </p>

    <FormDialog
        v-model:open="open"
        title="Move disk"
        submit-label="Move disk"
        :processing="form.processing"
        :submit-disabled="form.storage === null"
        @submit="submit"
    >
        <p class="text-sm">
            {{
                $t(
                    'The disk is copied from :storage to the chosen storage of the same node, while the server keeps running. Once the copy is in use, Proxmox deletes the old disk.',
                    {
                        storage:
                            options.storage ?? $t('the storage it is on now'),
                    },
                )
            }}
        </p>
        <Notice v-if="options.targets.length === 0">
            {{
                $t(
                    "The server's node has no other available storage that takes VM disks.",
                )
            }}
        </Notice>
        <FormField
            v-else
            label="Storage"
            for="disk_move_storage"
            :error="form.errors.storage"
        >
            <NativeSelect
                id="disk_move_storage"
                v-model="form.storage"
                :options="storageOptions"
                placeholder="Choose a storage"
                data-test="disk-move-storage"
            />
        </FormField>
    </FormDialog>
</template>

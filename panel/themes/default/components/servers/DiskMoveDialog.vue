<script setup lang="ts">
import { HardDrive } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import { Button } from '@/components/ui/button';
import {
    useServerDiskMove,
    type ServerDiskMoveProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerDiskMoveProps>();
const { open, form, storageOptions, show, submit } = useServerDiskMove(props);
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

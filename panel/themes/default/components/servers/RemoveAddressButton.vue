<script setup lang="ts">
import { Trash2 } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import {
    useRemoveAddress,
    type RemoveAddressProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<RemoveAddressProps>();
const { open, form, errors, confirm } = useRemoveAddress(props);
</script>

<template>
    <Dialog
        v-model:open="open"
        @update:open="(value: boolean) => value && form.clearErrors()"
    >
        <DialogTrigger as-child>
            <Button
                variant="ghost"
                size="icon-sm"
                class="text-destructive hover:bg-destructive/10 hover:text-destructive"
                :disabled="disabled"
                :aria-label="$t('Remove :address', { address })"
                :title="$t('Remove :address', { address })"
            >
                <Trash2 class="h-3.5 w-3.5" />
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogTitle>{{ $t('Remove :address?', { address }) }}</DialogTitle>
            <DialogDescription>
                {{
                    $t(
                        'The address is removed inside the server and from its firewall, released back to its pool, and its reverse DNS record is removed.',
                    )
                }}
            </DialogDescription>
            <p v-if="errors.addresses" class="text-sm text-destructive">
                {{ errors.addresses }}
            </p>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{ $t('Cancel') }}</Button>
                </DialogClose>
                <Button
                    variant="destructive"
                    :disabled="form.processing"
                    @click="confirm"
                >
                    <Spinner v-if="form.processing" />
                    {{ $t('Remove') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

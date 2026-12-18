<script setup lang="ts">
import { RefreshCw } from '@lucide/vue';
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
    useReapplyAddresses,
    type ReapplyAddressesProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ReapplyAddressesProps>();
const { open, processing, confirm } = useReapplyAddresses(props);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button variant="outline" size="sm" :disabled="disabled">
                <RefreshCw class="h-4 w-4" />
                {{ $t('Apply again') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogTitle>{{ $t('Apply the IP addresses again?') }}</DialogTitle>
            <DialogDescription>
                {{
                    $t(
                        'The firewall allows exactly the addresses listed here, and they are configured inside the server again through the guest agent. Use it when the server has lost an address. Nothing changes in the panel.',
                    )
                }}
            </DialogDescription>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{ $t('Cancel') }}</Button>
                </DialogClose>
                <Button :disabled="processing" @click="confirm">
                    <Spinner v-if="processing" />
                    {{ $t('Apply again') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

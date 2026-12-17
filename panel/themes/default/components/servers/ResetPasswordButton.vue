<script setup lang="ts">
import { KeyRound } from '@lucide/vue';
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
    useServerPasswordReset,
    type ServerPasswordResetProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerPasswordResetProps>();
const { open, processing, confirm } = useServerPasswordReset(props);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button variant="outline" size="sm" :disabled="disabled">
                <KeyRound class="h-4 w-4" />
                {{ $t('Reset root password') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogTitle>{{ $t('Set a new root password?') }}</DialogTitle>
            <DialogDescription>
                {{
                    $t(
                        'A new random password is set inside the running server and the current one stops working. You can see the new password once on this page.',
                    )
                }}
            </DialogDescription>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{ $t('Cancel') }}</Button>
                </DialogClose>
                <Button :disabled="processing" @click="confirm">
                    <Spinner v-if="processing" />
                    {{ $t('Reset root password') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

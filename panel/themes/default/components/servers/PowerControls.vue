<script setup lang="ts">
import type { ServerPower, PowerAction } from '@proxmotion/theme-sdk';
import { usePowerController } from '@/composables/useServerPower';
import { ChevronDown, Pause, Play, Power, RotateCw, Square } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';

import type { RouteDefinition } from '@/wayfinder';

/**
 * Start, shut down, reboot and stop for an active server, with a confirmation
 * for everything but start. Only the usual action is a button (Start when the
 * server is off, Reboot when it runs); Shut down and Stop, rarer and the
 * latter like pulling the plug, sit in the menu beside it. The power state
 * itself is `PowerStateBadge`, on the page's state line.
 */
const props = defineProps<{
    /** Proxmox power state; undefined while loading, null when unknown. */
    power: string | null | undefined;
    /** A task is queued or running for the server. */
    busy: boolean;
    /** Wayfinder route of the power endpoint for an action. */
    action: (action: PowerAction) => RouteDefinition<'post'>;
    /** Named in the confirmation, so it is clear which server is affected. */
    hostname?: string;
    /** Offer Suspend in the menu too: on a phone it is otherwise at the bottom of the page. */
    canSuspend?: boolean;
    controller?: ServerPower;
}>();

const emit = defineEmits<{ suspend: [] }>();

// Older callers only supply a Wayfinder callback. Its destination identifies the target.
const controller =
    props.controller ??
    usePowerController(
        () => ({
            server: {
                uuid: props.action('start').url,
                hostname: props.hostname ?? '',
                status: 'active',
            },
            power: props.power,
            busy: props.busy,
        }),
        (_, action) => props.action(action),
    );
const {
    options,
    blocked,
    processing,
    pending: confirming,
    error,
    choose,
    confirm,
    cancel,
} = controller;
const icons = { start: Play, reboot: RotateCw, shutdown: Power, stop: Square };
const primary: PowerAction[] = ['start', 'reboot'];
const buttons = computed(() =>
    options.value.filter((item) => primary.includes(item.value)),
);
const menu = computed(() =>
    options.value.filter((item) => !primary.includes(item.value)),
);
</script>

<template>
    <!-- Its buttons join the page's row of actions, so they wrap with it. -->
    <div class="contents">
        <Button
            v-for="item in buttons"
            :key="item.value"
            variant="outline"
            size="sm"
            :disabled="blocked || processing"
            @click="choose(item.value)"
        >
            <component :is="icons[item.value]" class="h-4 w-4" />
            {{ $t(item.label) }}
        </Button>
        <DropdownMenu v-if="menu.length || canSuspend">
            <DropdownMenuTrigger as-child>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="blocked || processing"
                    data-test="power-menu"
                >
                    {{ $t('More') }}
                    <ChevronDown class="h-4 w-4" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem
                    v-for="item in menu"
                    :key="item.value"
                    :variant="item.value === 'stop' ? 'destructive' : 'default'"
                    :data-test="`power-${item.value}`"
                    @select="choose(item.value)"
                >
                    <component :is="icons[item.value]" class="h-4 w-4" />
                    {{ $t(item.label) }}
                </DropdownMenuItem>
                <template v-if="canSuspend">
                    <DropdownMenuSeparator v-if="menu.length" />
                    <DropdownMenuItem
                        data-test="power-suspend"
                        @select="emit('suspend')"
                    >
                        <Pause class="h-4 w-4" />
                        {{ $t('Suspend…') }}
                    </DropdownMenuItem>
                </template>
            </DropdownMenuContent>
        </DropdownMenu>

        <p v-if="error" role="alert" class="text-sm text-destructive">
            {{ error }}
        </p>
        <Dialog
            :open="confirming !== null"
            @update:open="(open) => !open && cancel()"
        >
            <DialogContent v-if="confirming">
                <DialogTitle>{{ $t(confirming.question) }}</DialogTitle>
                <p
                    v-if="confirming.hostname"
                    class="font-mono text-sm break-all text-muted-foreground"
                    data-test="power-confirm-hostname"
                >
                    {{ confirming.hostname }}
                </p>
                <DialogDescription>
                    {{ $t(confirming.description) }}
                </DialogDescription>
                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button variant="secondary">{{ $t('Cancel') }}</Button>
                    </DialogClose>
                    <Button
                        :variant="
                            confirming.value === 'stop'
                                ? 'destructive'
                                : 'default'
                        "
                        :disabled="processing"
                        @click="confirm()"
                    >
                        <Spinner v-if="processing" />
                        {{ $t(confirming.label) }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>

<script setup lang="ts">
import type { ServerDetailsProps } from '@proxmotion/theme-sdk';
import HostnameDialog from '@/components/servers/HostnameDialog.vue';
import ReinstallDialog from '@/components/servers/ReinstallDialog.vue';
import ResetPasswordButton from '@/components/servers/ResetPasswordButton.vue';

/** What support work needs most often, in a card or docked beside the page. */
defineProps<{
    server: ServerDetailsProps['server'];
    reinstallOptions: ServerDetailsProps['reinstallOptions'];
    sshKeys: string;
    busy: boolean;
    agentDown: boolean;
    vmBlocked: boolean;
    reinstallBlocked: boolean;
    /** Why some of them are unavailable, an English key. */
    blocked: string | null;
    docked?: boolean;
}>();
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border p-4"
        role="group"
        :aria-labelledby="`everyday-${server.uuid}`"
        :aria-describedby="
            blocked ? `everyday-reason-${server.uuid}` : undefined
        "
        data-test="everyday-tasks"
    >
        <h2 :id="`everyday-${server.uuid}`" class="font-medium">
            {{ $t('Everyday tasks') }}
        </h2>
        <div
            class="flex flex-wrap gap-2"
            :class="docked ? 'xl:flex-col xl:items-stretch' : ''"
        >
            <ResetPasswordButton
                :key="server.uuid + '-ResetPasswordButton'"
                :server="server.uuid"
                :disabled="busy || agentDown"
            />
            <ReinstallDialog
                :key="server.uuid + '-ReinstallDialog'"
                :server="server.uuid"
                :hostname="server.hostname"
                :options="reinstallOptions"
                :current-system="server.os_template"
                :ssh-keys="sshKeys"
                :disabled="reinstallBlocked"
            />
            <HostnameDialog
                :key="server.uuid + '-HostnameDialog'"
                :server="server.uuid"
                :hostname="server.hostname"
                :platform="server.platform"
                :disabled="vmBlocked"
            />
        </div>
        <p
            v-if="blocked"
            :id="`everyday-reason-${server.uuid}`"
            class="text-sm text-muted-foreground"
            data-test="everyday-reason"
        >
            {{ $t(blocked) }}
        </p>
    </section>
</template>

<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useFormatters,
    type NodeSystem,
} from '@proxmotion/theme-sdk';

/** What the node runs and how it was started, as Proxmox reports it (docs/adr/0098). */
defineProps<{ system: NodeSystem; nodeUuid: string }>();
const { formatDateTime } = useFormatters();
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border p-4"
        data-test="node-system"
    >
        <div>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-medium">{{ $t('System') }}</h2>
                <Link
                    v-if="system.pending_updates != null"
                    :href="screenLinks.nodeUpdates({ node: nodeUuid })"
                    class="text-sm underline"
                    data-test="node-updates-link"
                    >{{
                        $t('Updates: :count', {
                            count: String(system.pending_updates),
                        })
                    }}</Link
                >
            </div>
            <p v-if="system.read_at" class="text-xs text-muted-foreground">
                {{
                    $t('Read from Proxmox: :time', {
                        time: formatDateTime(system.read_at),
                    })
                }}
            </p>
            <p v-else class="text-sm text-muted-foreground">
                {{ $t('Not read yet. The next sync reads it.') }}
            </p>
        </div>

        <p
            v-if="system.error"
            class="text-sm text-status-warning-text"
            data-test="node-system-error"
        >
            {{
                $t('Could not be read at the last sync: :error', {
                    error: system.error,
                })
            }}
        </p>

        <dl
            v-if="system.read_at"
            class="grid gap-4 text-sm sm:grid-cols-2 xl:grid-cols-4"
        >
            <div>
                <dt class="text-muted-foreground">{{ $t('Proxmox VE') }}</dt>
                <dd class="font-medium">{{ system.manager ?? '—' }}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">
                    {{ $t('Debian release') }}
                </dt>
                <dd class="font-medium">{{ system.debian ?? '—' }}</dd>
                <dd class="text-xs text-muted-foreground">
                    {{ $t('From its package repositories') }}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">{{ $t('Last start') }}</dt>
                <dd class="font-medium" data-test="node-booted">
                    {{
                        system.booted_at
                            ? formatDateTime(system.booted_at)
                            : '—'
                    }}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">{{ $t('Started with') }}</dt>
                <dd class="font-medium" data-test="node-boot-mode">
                    {{
                        system.boot_mode === 'efi'
                            ? 'UEFI'
                            : system.boot_mode === 'legacy-bios'
                              ? $t('Legacy BIOS')
                              : '—'
                    }}
                </dd>
                <dd
                    v-if="system.secure_boot !== null"
                    class="text-xs text-muted-foreground"
                >
                    {{
                        system.secure_boot
                            ? $t('Secure Boot is on')
                            : $t('Secure Boot is off')
                    }}
                </dd>
            </div>
            <div class="sm:col-span-2">
                <dt class="text-muted-foreground">
                    {{ $t('Running kernel') }}
                </dt>
                <dd class="font-mono text-xs break-all">
                    {{ system.kernel ?? '—' }}
                </dd>
                <dd
                    v-if="system.newer_kernel"
                    class="mt-1 text-xs text-status-warning-text"
                    data-test="node-newer-kernel"
                >
                    {{
                        $t(
                            'A newer kernel is installed: :kernel. The node uses it after a restart, unless another one is pinned there.',
                            { kernel: system.newer_kernel },
                        )
                    }}
                </dd>
                <dd
                    v-if="system.kernels.length > 0"
                    class="mt-1 text-xs break-words text-muted-foreground"
                >
                    {{
                        $t('Installed: :names', {
                            names: system.kernels.join(', '),
                        })
                    }}
                </dd>
            </div>
            <div class="sm:col-span-2">
                <dt class="text-muted-foreground">{{ $t('Processor') }}</dt>
                <dd class="font-medium">{{ system.cpu_model ?? '—' }}</dd>
                <dd class="text-xs text-muted-foreground">
                    {{
                        $t(
                            'Sockets: :sockets · Cores: :cores · Threads: :threads',
                            {
                                sockets: String(system.sockets ?? '—'),
                                cores: String(system.cores ?? '—'),
                                threads: String(system.threads ?? '—'),
                            },
                        )
                    }}
                    <template v-if="system.architecture">
                        · {{ system.architecture }}</template
                    >
                </dd>
            </div>
        </dl>
    </section>
</template>

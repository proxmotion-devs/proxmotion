<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Check, Eye, EyeOff, Play, Square, TriangleAlert } from '@lucide/vue';
import AntiSpoofingPrompt from '@/components/servers/AntiSpoofingPrompt.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    screenLinks,
    useDriftActions,
    type Drift,
} from '@proxmotion/theme-sdk';
const props = defineProps<{
    drifts: Drift[];
    /** Show the server's hostname (off on the server page itself). */
    withServer?: boolean;
    /** Ignored drifts: only *Show again* is offered. */
    ignored?: boolean;
}>();
const {
    pending,
    busy,
    resolve,
    typeLabels,
    problemSentence,
    cardDifferences,
    resources,
    list,
    formatDateTime,
} = useDriftActions(props);
</script>

<template>
    <ul class="flex flex-col divide-y rounded-xl border">
        <li
            v-for="drift in drifts"
            :key="drift.uuid"
            class="flex flex-wrap items-start justify-between gap-4 p-4"
        >
            <div class="flex min-w-0 items-start gap-3">
                <TriangleAlert
                    class="mt-0.5 h-4 w-4 shrink-0 text-status-warning-text"
                />
                <div class="flex min-w-0 flex-col gap-1 text-sm">
                    <p class="font-medium">
                        {{ $t(typeLabels[drift.type]) }}
                        <template v-if="withServer && drift.server">
                            ·
                            <Link
                                :href="
                                    screenLinks.showServer(drift.server.uuid)
                                "
                                class="font-mono hover:underline"
                                >{{ drift.server.hostname }}</Link
                            >
                        </template>
                    </p>

                    <p class="text-muted-foreground">
                        <template v-if="drift.type === 'missing_vm'">
                            {{
                                $t(
                                    'VM :vmid is not on the cluster any more. It may have been deleted in Proxmox.',
                                    { vmid: String(drift.vmid) },
                                )
                            }}
                        </template>
                        <template v-else-if="drift.type === 'node_mismatch'">
                            {{
                                $t(
                                    'Recorded on :expected, running on :actual.',
                                    {
                                        expected: String(drift.expected?.node),
                                        actual: String(drift.actual?.node),
                                    },
                                )
                            }}
                        </template>
                        <template
                            v-else-if="drift.type === 'resource_mismatch'"
                        >
                            {{
                                $t('Panel: :expected. Proxmox: :actual.', {
                                    expected: resources(drift.expected),
                                    actual: resources(drift.actual),
                                })
                            }}
                        </template>
                        <template
                            v-else-if="
                                drift.type === 'power_mismatch' &&
                                drift.expected?.status === 'running'
                            "
                        >
                            {{
                                $t(
                                    'The server is active but its VM is stopped.',
                                )
                            }}
                        </template>
                        <template v-else-if="drift.type === 'power_mismatch'">
                            {{
                                $t(
                                    'The server is suspended but its VM is running.',
                                )
                            }}
                        </template>
                        <template
                            v-else-if="drift.type === 'firewall_mismatch'"
                        >
                            {{ problemSentence(drift.actual?.problems) }}
                            <span
                                v-for="line in cardDifferences(drift.actual)"
                                :key="line"
                                class="block"
                                data-test="card-difference"
                                >{{ line }}</span
                            >
                            <template v-if="list(drift.actual?.extra).length">
                                {{
                                    $t('Not assigned to it: :addresses.', {
                                        addresses: list(
                                            drift.actual?.extra,
                                        ).join(', '),
                                    })
                                }}
                            </template>
                            <template v-if="list(drift.actual?.missing).length">
                                {{
                                    $t('Missing: :addresses.', {
                                        addresses: list(
                                            drift.actual?.missing,
                                        ).join(', '),
                                    })
                                }}
                            </template>
                        </template>
                        <template v-else>
                            {{
                                $t(
                                    'VM :vmid (:name) is in the resource pool but the panel does not manage it.',
                                    {
                                        vmid: String(drift.vmid),
                                        name: String(drift.actual?.name ?? '—'),
                                    },
                                )
                            }}
                        </template>
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ drift.cluster.name }} · VMID {{ drift.vmid }} ·
                        {{
                            $t('Since :time', {
                                time: formatDateTime(drift.first_seen_at),
                            })
                        }}
                    </p>
                </div>
            </div>

            <div v-if="ignored" class="flex flex-wrap items-center gap-2">
                <span
                    v-if="drift.dismissed_at"
                    class="text-xs text-muted-foreground"
                >
                    {{
                        $t('Ignored :time', {
                            time: formatDateTime(drift.dismissed_at),
                        })
                    }}
                </span>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="pending !== null"
                    :data-test="`drift-restore-${drift.vmid}`"
                    @click="resolve(drift, 'restore')"
                >
                    <Spinner v-if="busy('restore:' + drift.uuid)" />
                    <Eye v-else class="h-4 w-4" />
                    {{ $t('Show again') }}
                </Button>
            </div>
            <div v-else class="flex flex-wrap gap-2">
                <Button
                    v-if="
                        drift.type === 'node_mismatch' ||
                        drift.type === 'resource_mismatch'
                    "
                    variant="outline"
                    size="sm"
                    :disabled="pending !== null"
                    @click="resolve(drift, 'accept')"
                >
                    <Spinner v-if="busy('accept:' + drift.uuid)" />
                    <Check v-else class="h-4 w-4" />
                    {{ $t('Accept Proxmox values') }}
                </Button>
                <Button
                    v-if="drift.type === 'missing_vm'"
                    variant="outline"
                    size="sm"
                    :disabled="pending !== null"
                    @click="resolve(drift, 'error')"
                >
                    <Spinner v-if="busy('error:' + drift.uuid)" />
                    <TriangleAlert v-else class="h-4 w-4" />
                    {{ $t('Mark server as failed') }}
                </Button>
                <Button
                    v-if="drift.type === 'power_mismatch'"
                    variant="outline"
                    size="sm"
                    :disabled="pending !== null"
                    @click="resolve(drift, 'power')"
                >
                    <Spinner v-if="busy('power:' + drift.uuid)" />
                    <Play
                        v-else-if="drift.expected?.status === 'running'"
                        class="h-4 w-4"
                    />
                    <Square v-else class="h-4 w-4" />
                    {{
                        $t(
                            drift.expected?.status === 'running'
                                ? 'Start VM'
                                : 'Stop VM again',
                        )
                    }}
                </Button>
                <AntiSpoofingPrompt
                    v-if="drift.type === 'firewall_mismatch' && drift.server"
                    :disabled="pending !== null"
                    :submit="(finish) => resolve(drift, 'firewall', finish)"
                    :addresses="list(drift.expected?.addresses)"
                />
                <Button
                    v-if="drift.type === 'unmanaged_vm'"
                    as-child
                    variant="outline"
                    size="sm"
                >
                    <Link :href="screenLinks.adopt()">{{ $t('Adopt') }}</Link>
                </Button>
                <Button
                    variant="ghost"
                    size="sm"
                    :disabled="pending !== null"
                    @click="resolve(drift, 'dismiss')"
                >
                    <Spinner v-if="busy('dismiss:' + drift.uuid)" />
                    <EyeOff v-else class="h-4 w-4" />
                    {{ $t('Dismiss') }}
                </Button>
            </div>
        </li>
    </ul>
</template>

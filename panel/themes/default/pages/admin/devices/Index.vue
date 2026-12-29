<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    deviceStatus,
    overview,
    screenLinks,
    useDevices,
    useFormatters,
    type DevicesProps,
} from '@proxmotion/theme-sdk';
import Heading from '@/components/Heading.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Pagination from '@/components/admin/Pagination.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Devices', href: screenLinks.devices() }],
    },
});

const props = defineProps<DevicesProps>();
const { form, filters: choices, apply } = useDevices(props);
const { healthTone, healthLabel } = overview;
const { formatDateTime } = useFormatters();
</script>

<template>
    <Head :title="$t('Devices')" />
    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Devices"
            description="The latest reading from each extension. Open a device to see its parts and history."
        />
        <form class="flex flex-wrap gap-2" @submit.prevent="apply">
            <Input
                v-model="form.search"
                type="search"
                class="sm:max-w-xs"
                :placeholder="$t('Search by name')"
                :aria-label="$t('Search by name')"
            />
            <NativeSelect
                v-for="filter in choices"
                :key="filter.key"
                v-model="form[filter.key]"
                :options="filter.options"
                :aria-label="$t(filter.label)"
                class="max-w-full sm:w-auto"
                @change="apply"
            />
            <Button type="submit" variant="outline">{{ $t('Search') }}</Button>
        </form>
        <div class="overflow-x-auto rounded-xl border">
            <table
                class="w-full text-left text-sm [&_td]:px-4 [&_td]:py-3 [&_th]:px-4 [&_th]:py-3 [&_th]:font-medium"
            >
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th>{{ $t('Device') }}</th>
                        <th>{{ $t('Extension') }}</th>
                        <th>{{ $t('Node') }} / {{ $t('Location') }}</th>
                        <th>{{ $t('Health') }}</th>
                        <th>{{ $t('Reading status') }}</th>
                        <th>{{ $t('Last reading') }}</th>
                        <th>{{ $t('Responsible') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="device in devices.data"
                        :key="device.uuid"
                        class="border-t hover:bg-muted/30"
                    >
                        <td>
                            <Link
                                :href="
                                    screenLinks.extensionDevice(
                                        device.extension_key,
                                        device.uuid,
                                    )
                                "
                                class="font-medium underline-offset-4 hover:underline"
                            >
                                {{ device.name }}
                            </Link>
                        </td>
                        <td>{{ device.extension }}</td>
                        <td>{{ device.node ?? device.location ?? '—' }}</td>
                        <td>
                            <StatusBadge
                                :tone="healthTone[device.health]"
                                :label="healthLabel[device.health]"
                            />
                        </td>
                        <td><StatusBadge v-bind="deviceStatus(device)" /></td>
                        <td class="whitespace-nowrap">
                            {{
                                device.read_at
                                    ? formatDateTime(device.read_at)
                                    : $t('Not read yet')
                            }}
                        </td>
                        <td>{{ device.responsible ?? '—' }}</td>
                    </tr>
                </tbody>
            </table>
            <p
                v-if="!devices.data.length"
                class="border-t py-10 text-center text-sm text-muted-foreground"
                role="status"
            >
                {{ $t('No devices match these filters.') }}
            </p>
        </div>
        <Pagination :paginator="devices" />
    </div>
</template>

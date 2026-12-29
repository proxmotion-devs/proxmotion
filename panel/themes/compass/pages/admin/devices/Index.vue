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
import Pagination from '../../../components/admin/Pagination.vue';
import StatusBadge from '../../../components/admin/StatusBadge.vue';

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
    <section data-compass="devices/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Devices') }}</h1>
        <p>
            {{
                $t(
                    'The latest reading from each extension. Open a device to see its parts and history.',
                )
            }}
        </p>
        <form class="flex flex-wrap gap-2" @submit.prevent="apply">
            <input
                v-model="form.search"
                type="search"
                :aria-label="$t('Search by name')"
                :placeholder="$t('Search by name')"
            />
            <select
                v-for="filter in choices"
                :key="filter.key"
                v-model="form[filter.key]"
                :aria-label="$t(filter.label)"
                @change="apply"
            >
                <option
                    v-for="item in filter.options"
                    :key="item.value"
                    :value="item.value"
                >
                    {{ item.label }}
                </option>
            </select>
            <button type="submit">{{ $t('Search') }}</button>
        </form>
        <p v-if="!devices.data.length" role="status">
            {{ $t('No devices match these filters.') }}
        </p>
        <article
            v-for="device in devices.data"
            :key="device.uuid"
            class="grid gap-1 border-t pt-3"
        >
            <h2 class="flex flex-wrap items-center gap-2 wrap-anywhere">
                <Link
                    :href="
                        screenLinks.extensionDevice(
                            device.extension_key,
                            device.uuid,
                        )
                    "
                >
                    {{ device.name }}
                </Link>
                <StatusBadge
                    :tone="healthTone[device.health]"
                    :label="healthLabel[device.health]"
                />
                <StatusBadge v-bind="deviceStatus(device)" />
            </h2>
            <p class="wrap-anywhere">
                {{ device.extension }} ·
                {{ device.node ?? device.location ?? '—' }}
            </p>
            <p v-if="device.responsible" class="text-sm">
                {{ $t('Responsible: :name', { name: device.responsible }) }}
            </p>
            <p class="text-sm">
                {{
                    device.read_at
                        ? $t('Read :time', {
                              time: formatDateTime(device.read_at),
                          })
                        : $t('Not read yet')
                }}
            </p>
        </article>
        <Pagination :paginator="devices" />
    </section>
</template>

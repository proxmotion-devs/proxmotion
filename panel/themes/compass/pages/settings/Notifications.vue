<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    screenLinks,
    useNotifications,
    type NotificationsProps,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Notification settings',
                href: screenLinks.notificationsSettings(),
            },
        ],
    },
});
const props = defineProps<NotificationsProps>();
const { form, toggle, submit } = useNotifications(props);
</script>
<template>
    <section
        class="compass-panel space-y-4"
        data-compass="settings/Notifications"
    >
        <Head title="Notification settings" />
        <h1>{{ $t('Notification settings') }}</h1>
        <p v-if="!enabled">
            {{
                $t(
                    'Notifications are turned off for the whole panel. An administrator can turn them on under Panel settings.',
                )
            }}
        </p>
        <p v-if="!verified">
            {{ $t('Your email address is not verified, so you get no mail.') }}
        </p>
        <form @submit.prevent="submit" class="grid gap-3">
            <label v-for="event in events" :key="event.value"
                ><input
                    type="checkbox"
                    :checked="form.events.includes(event.value)"
                    @change="
                        toggle(
                            event.value,
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />{{ $t(event.label) }}</label
            >
            <p v-if="form.errors.events" role="alert">
                {{ form.errors.events }}
            </p>
            <button type="submit" :disabled="form.processing">
                {{ $t('Save') }}
            </button>
            <p role="status" v-if="form.saved">{{ $t('Saved.') }}</p>
        </form>
    </section>
</template>

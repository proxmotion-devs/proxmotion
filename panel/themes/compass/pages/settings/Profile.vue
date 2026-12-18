<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { screenLinks, useProfile } from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Profile settings', href: screenLinks.profileSettings() },
        ],
    },
});
const { form, verification, sent, submit } = useProfile();
</script>
<template>
    <section class="compass-panel space-y-4" data-compass="settings/Profile">
        <Head title="Profile settings" />
        <h1>{{ $t('Profile settings') }}</h1>
        <form @submit.prevent="submit" class="grid gap-3">
            <label
                >{{ $t('Name')
                }}<input
                    required
                    name="name"
                    autocomplete="name"
                    v-model="form.name"
            /></label>
            <p v-if="form.errors.name" role="alert">{{ form.errors.name }}</p>
            <label
                >{{ $t('Email address')
                }}<input
                    name="email"
                    type="email"
                    required
                    autocomplete="username"
                    v-model="form.email"
            /></label>
            <p v-if="form.errors.email" role="alert">{{ form.errors.email }}</p>
            <button type="submit" :disabled="form.processing">
                {{ $t('Save') }}
            </button>
            <p role="status" v-if="form.saved">{{ $t('Saved.') }}</p>
        </form>
        <aside v-if="verification">
            <Link :href="verification" as="button">{{
                $t('Click here to re-send the verification email.')
            }}</Link>
            <p v-if="sent" role="status">
                {{
                    $t(
                        'A new verification link has been sent to your email address.',
                    )
                }}
            </p>
        </aside>
    </section>
</template>

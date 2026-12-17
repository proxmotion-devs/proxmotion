<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    useAdministrators,
    type AdministratorsProps,
} from '@proxmotion/theme-sdk';
defineProps<AdministratorsProps>();
const { form, dialogOpen, submit, openForm } = useAdministrators();
</script>
<template>
    <Head :title="$t('Administrators')" />
    <section>
        <h1>{{ $t('Administrators') }}</h1>
        <ul>
            <li v-for="user in users" :key="user.uuid">
                {{ user.name }} · {{ user.email }} ·
                {{ $t('Two-factor authentication') }}
                {{ user.two_factor ? '✓' : '—' }}
            </li>
        </ul>
        <button :disabled="dialogOpen || form.processing" @click="openForm">
            {{ $t('Add administrator') }}
        </button>
        <form v-if="dialogOpen" @submit.prevent="submit">
            <label
                >{{ $t('Name') }}<input required v-model="form.name"
            /></label>
            <label
                >{{ $t('Email address')
                }}<input type="email" required v-model="form.email"
            /></label>
            <label
                >{{ $t('Password')
                }}<input
                    type="password"
                    autocomplete="new-password"
                    required
                    v-model="form.password"
            /></label>
            <button :disabled="form.processing">
                {{ $t('Add administrator') }}</button
            ><button type="button" @click="dialogOpen = false">
                {{ $t('Cancel') }}
            </button>
        </form>
        <p role="alert" v-for="(error, key) in form.errors" :key="key">
            {{ error }}
        </p>
    </section>
</template>

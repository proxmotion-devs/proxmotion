<script setup lang="ts">
import { screenLinks, useProfile } from '@proxmotion/theme-sdk';
import { Head } from '@inertiajs/vue3';
import { Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Profile settings',
                href: screenLinks.profileSettings(),
            },
        ],
    },
});

const { form, submit, verification, sent } = useProfile();
</script>

<template>
    <Head title="Profile settings" />

    <h1 class="sr-only">{{ $t('Profile settings') }}</h1>

    <div class="flex flex-col space-y-6">
        <Heading
            variant="small"
            title="Profile"
            description="Update your name and email address"
        />

        <form @submit.prevent="submit" class="space-y-6">
            <div class="grid gap-2">
                <Label for="name">{{ $t('Name') }}</Label>
                <Input
                    id="name"
                    class="mt-1 block w-full"
                    name="name"
                    v-model="form.name"
                    required
                    autocomplete="name"
                    :placeholder="$t('Full name')"
                />
                <InputError class="mt-2" :message="form.errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="email">{{ $t('Email address') }}</Label>
                <Input
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    name="email"
                    v-model="form.email"
                    required
                    autocomplete="username"
                    :placeholder="$t('Email address')"
                />
                <InputError class="mt-2" :message="form.errors.email" />
            </div>

            <div v-if="verification">
                <p class="-mt-4 text-sm text-muted-foreground">
                    {{ $t('Your email address is unverified.') }}
                    <Link
                        :href="verification"
                        as="button"
                        class="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                    >
                        {{
                            $t('Click here to re-send the verification email.')
                        }}
                    </Link>
                </p>

                <div
                    v-if="sent"
                    class="mt-2 text-sm font-medium text-status-success-foreground"
                >
                    {{
                        $t(
                            'A new verification link has been sent to your email address.',
                        )
                    }}
                </div>
            </div>

            <div class="flex items-center gap-4">
                <Button
                    :disabled="form.processing"
                    data-test="update-profile-button"
                    >{{ $t('Save') }}</Button
                >
            </div>
            <p role="status" v-if="form.saved">{{ $t('Saved.') }}</p>
        </form>
    </div>
</template>

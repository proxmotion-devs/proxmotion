<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useExtensions,
    useFormatters,
    useLocale,
    type ExtensionsProps,
} from '@proxmotion/theme-sdk';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import ExtensionFacts from '@/components/admin/ExtensionFacts.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Extensions', href: screenLinks.extensions() }],
    },
});
const props = defineProps<ExtensionsProps>();
const {
    search,
    category,
    categories,
    states,
    rows,
    form,
    review,
    refusal,
    installable,
    confirmPassword,
    choose,
    install,
    clear,
} = useExtensions(props);
const { t } = useLocale();
const { formatDateTime } = useFormatters();
const options = computed(() => [
    { value: '', label: t('All categories') },
    ...Object.entries(categories).map(([value, label]) => ({
        value,
        label: t(label),
    })),
]);
</script>

<template>
    <Head :title="$t('Extensions')" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Extensions"
            description="Extensions read devices next to the panel, such as server hardware, a NAS or a UPS. They run apart from the panel, without its data, and send a device only the requests listed here."
        />

        <Notice v-if="refusal" tone="danger" role="alert">
            {{ refusal }}
        </Notice>

        <section
            v-if="manage"
            class="grid gap-4 rounded-lg border p-4"
            :aria-label="$t('Install an extension')"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="font-medium">
                        {{ $t('Install an extension') }}
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                'Choose a signed .proxext package. Nothing is installed before you have seen what it is.',
                            )
                        }}
                    </p>
                </div>
                <Button
                    v-if="!confirmed"
                    type="button"
                    data-test="unlock"
                    @click="confirmPassword"
                >
                    {{ $t('Confirm password to continue') }}
                </Button>
                <Button v-else as-child :disabled="form.processing">
                    <label class="cursor-pointer">
                        <Spinner v-if="form.processing" />
                        {{ $t('Choose package') }}
                        <input
                            type="file"
                            accept=".proxext,.zip"
                            class="sr-only"
                            :disabled="form.processing"
                            data-test="package"
                            @change="choose"
                        />
                    </label>
                </Button>
            </div>

            <div
                v-if="review"
                class="grid gap-4 border-t pt-4"
                data-test="review"
            >
                <div>
                    <h3 class="font-medium wrap-anywhere">
                        {{ review.details.name }} {{ review.details.version }}
                    </h3>
                    <p class="text-sm wrap-anywhere text-muted-foreground">
                        {{ review.details.publisher }} ·
                        {{ $t(categories[review.details.category]) }}
                    </p>
                    <p class="mt-2 text-sm wrap-anywhere">
                        {{ review.details.description }}
                    </p>
                </div>
                <Notice v-if="review.objections.length" tone="danger">
                    <ul class="grid gap-1">
                        <li v-for="item in review.objections" :key="item.key">
                            {{ $t(item.key, item.params) }}
                        </li>
                    </ul>
                </Notice>
                <Notice v-else-if="!review.allowed" tone="danger">
                    {{
                        $t(
                            'Only an Owner may install the first extension of a publisher.',
                        )
                    }}
                </Notice>
                <Notice v-else-if="review.new_publisher">
                    {{
                        $t(
                            'This panel has nothing from this publisher yet. The name is only what the package says: compare the key below with the one the publisher shows on its own website.',
                        )
                    }}
                </Notice>
                <Notice v-if="review.changes">
                    <p>
                        {{
                            $t(
                                'It replaces version :version. The devices, their settings and their history are kept.',
                                { version: review.changes.from },
                            )
                        }}
                    </p>
                    <p v-if="review.changes.connection">
                        {{
                            $t(
                                'It connects or signs in to the devices in another way than before.',
                            )
                        }}
                    </p>
                    <template v-if="review.changes.requests.length">
                        <p>{{ $t('New requests it may send:') }}</p>
                        <ul>
                            <li
                                v-for="request in review.changes.requests"
                                :key="request"
                                class="wrap-anywhere"
                            >
                                <code class="text-xs">{{ request }}</code>
                            </li>
                        </ul>
                    </template>
                </Notice>
                <ExtensionFacts :details="review.details" />
                <div class="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        :disabled="!installable"
                        data-test="install"
                        @click="install"
                    >
                        <Spinner v-if="form.processing" />
                        {{
                            $t(
                                review.new_publisher
                                    ? 'Trust publisher and install'
                                    : review.changes
                                      ? 'Update'
                                      : 'Install',
                            )
                        }}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="form.processing"
                        @click="clear"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                </div>
            </div>
        </section>

        <section class="grid gap-3" :aria-label="$t('Installed extensions')">
            <h2 class="font-medium">{{ $t('Installed extensions') }}</h2>
            <p
                v-if="extensions.length === 0"
                role="status"
                class="rounded-lg border p-4 text-sm text-muted-foreground"
            >
                {{ $t('No extension is installed.') }}
            </p>
            <template v-else>
                <div class="flex flex-wrap gap-2">
                    <Input
                        v-model="search"
                        type="search"
                        class="max-w-xs"
                        :placeholder="$t('Search')"
                        :aria-label="$t('Search')"
                    />
                    <NativeSelect
                        v-model="category"
                        class="w-auto"
                        :options="options"
                        :aria-label="$t('Category')"
                    />
                </div>
                <p v-if="rows.length === 0" role="status" class="text-sm">
                    {{ $t('No extension matches.') }}
                </p>
                <ul class="grid gap-3">
                    <li
                        v-for="extension in rows"
                        :key="extension.key"
                        class="grid gap-3 rounded-lg border p-4"
                    >
                        <div
                            class="flex flex-wrap items-start justify-between gap-3"
                        >
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="font-medium wrap-anywhere">
                                        <Link
                                            :href="
                                                screenLinks.extension(
                                                    extension.key,
                                                )
                                            "
                                            class="underline-offset-4 hover:underline"
                                        >
                                            {{ extension.name }}
                                            {{ extension.version }}
                                        </Link>
                                    </h3>
                                    <StatusBadge
                                        :tone="states[extension.state].tone"
                                        :label="states[extension.state].label"
                                    />
                                </div>
                                <p
                                    v-if="extension.details"
                                    class="text-sm wrap-anywhere text-muted-foreground"
                                >
                                    {{ extension.details.publisher }} ·
                                    {{
                                        $t(
                                            categories[
                                                extension.details.category
                                            ],
                                        )
                                    }}
                                </p>
                            </div>
                            <p
                                v-if="extension.devices"
                                class="text-sm text-muted-foreground"
                            >
                                {{
                                    $t('Devices: :count', {
                                        count: String(extension.devices),
                                    })
                                }}
                                <span
                                    v-if="extension.failing"
                                    class="text-status-danger-text"
                                >
                                    ·
                                    {{
                                        $t('not read: :count', {
                                            count: String(extension.failing),
                                        })
                                    }}
                                </span>
                            </p>
                        </div>
                        <Notice
                            v-if="extension.problem"
                            :tone="
                                extension.state === 'damaged'
                                    ? 'danger'
                                    : 'warning'
                            "
                        >
                            {{ $t(extension.problem) }}
                        </Notice>
                        <template v-if="extension.details">
                            <p class="text-sm wrap-anywhere">
                                {{ extension.details.description }}
                            </p>
                            <details>
                                <summary class="cursor-pointer text-sm">
                                    {{ $t('Details') }}
                                </summary>
                                <ExtensionFacts
                                    class="mt-3"
                                    :details="extension.details"
                                />
                            </details>
                        </template>
                        <p
                            v-if="extension.installed_at"
                            class="text-xs text-muted-foreground"
                        >
                            {{
                                extension.installed_by
                                    ? $t('Installed :time by :name', {
                                          time: formatDateTime(
                                              extension.installed_at,
                                          ),
                                          name: extension.installed_by,
                                      })
                                    : $t('Installed :time', {
                                          time: formatDateTime(
                                              extension.installed_at,
                                          ),
                                      })
                            }}
                        </p>
                    </li>
                </ul>
            </template>
        </section>
    </div>
</template>

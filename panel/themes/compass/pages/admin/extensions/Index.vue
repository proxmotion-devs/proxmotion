<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useExtensions,
    useFormatters,
    type ExtensionsProps,
} from '@proxmotion/theme-sdk';
import ExtensionFacts from '../../../components/admin/ExtensionFacts.vue';
import StatusBadge from '../../../components/admin/StatusBadge.vue';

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
const { formatDateTime } = useFormatters();
</script>

<template>
    <Head :title="$t('Extensions')" />
    <section data-compass="extensions/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Extensions') }}</h1>
        <p>
            {{
                $t(
                    'Extensions read devices next to the panel, such as server hardware, a NAS or a UPS. They run apart from the panel, without its data, and send a device only the requests listed here.',
                )
            }}
        </p>

        <p v-if="refusal" role="alert" class="wrap-anywhere text-destructive">
            {{ refusal }}
        </p>

        <template v-if="manage">
            <h2>{{ $t('Install an extension') }}</h2>
            <p>
                {{
                    $t(
                        'Choose a signed .proxext package. Nothing is installed before you have seen what it is.',
                    )
                }}
            </p>
            <button
                v-if="!confirmed"
                type="button"
                class="justify-self-start"
                @click="confirmPassword"
            >
                {{ $t('Confirm password to continue') }}
            </button>
            <label v-else class="grid gap-1 justify-self-start">
                {{ $t('Choose package') }}
                <input
                    type="file"
                    accept=".proxext,.zip"
                    :disabled="form.processing"
                    @change="choose"
                />
            </label>
            <div v-if="review" class="grid gap-3 border-t pt-4">
                <h3 class="wrap-anywhere">
                    {{ review.details.name }} {{ review.details.version }} ·
                    {{ review.details.publisher }}
                </h3>
                <p class="wrap-anywhere">{{ review.details.description }}</p>
                <ul v-if="review.objections.length" role="alert">
                    <li v-for="item in review.objections" :key="item.key">
                        {{ $t(item.key, item.params) }}
                    </li>
                </ul>
                <p v-else-if="!review.allowed" role="alert">
                    {{
                        $t(
                            'Only an Owner may install the first extension of a publisher.',
                        )
                    }}
                </p>
                <p v-else-if="review.new_publisher" role="alert">
                    {{
                        $t(
                            'This panel has nothing from this publisher yet. The name is only what the package says: compare the key below with the one the publisher shows on its own website.',
                        )
                    }}
                </p>
                <div v-if="review.changes" class="grid gap-1">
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
                </div>
                <ExtensionFacts :details="review.details" />
                <div class="flex flex-wrap gap-2">
                    <button
                        type="button"
                        :disabled="!installable"
                        @click="install"
                    >
                        {{
                            $t(
                                review.new_publisher
                                    ? 'Trust publisher and install'
                                    : review.changes
                                      ? 'Update'
                                      : 'Install',
                            )
                        }}
                    </button>
                    <button
                        type="button"
                        :disabled="form.processing"
                        @click="clear"
                    >
                        {{ $t('Cancel') }}
                    </button>
                </div>
            </div>
        </template>

        <h2>{{ $t('Installed extensions') }}</h2>
        <p v-if="extensions.length === 0" role="status">
            {{ $t('No extension is installed.') }}
        </p>
        <template v-else>
            <div class="flex flex-wrap gap-2">
                <input
                    v-model="search"
                    type="search"
                    :placeholder="$t('Search')"
                    :aria-label="$t('Search')"
                />
                <select v-model="category" :aria-label="$t('Category')">
                    <option value="">{{ $t('All categories') }}</option>
                    <option
                        v-for="(label, value) in categories"
                        :key="value"
                        :value="value"
                    >
                        {{ $t(label) }}
                    </option>
                </select>
            </div>
            <p v-if="rows.length === 0" role="status">
                {{ $t('No extension matches.') }}
            </p>
            <article
                v-for="extension in rows"
                :key="extension.key"
                class="grid gap-2 border-t pt-4"
            >
                <h3 class="flex flex-wrap items-center gap-2 wrap-anywhere">
                    <Link :href="screenLinks.extension(extension.key)">
                        {{ extension.name }} {{ extension.version }}
                    </Link>
                    <StatusBadge
                        :tone="states[extension.state].tone"
                        :label="states[extension.state].label"
                    />
                </h3>
                <p v-if="extension.problem" role="alert">
                    {{ $t(extension.problem) }}
                </p>
                <template v-if="extension.details">
                    <p class="wrap-anywhere">
                        {{ extension.details.publisher }} ·
                        {{ $t(categories[extension.details.category]) }}
                    </p>
                    <p class="wrap-anywhere">
                        {{ extension.details.description }}
                    </p>
                    <details>
                        <summary>{{ $t('Details') }}</summary>
                        <ExtensionFacts
                            class="mt-3"
                            :details="extension.details"
                        />
                    </details>
                </template>
                <p v-if="extension.installed_at" class="text-sm">
                    {{
                        $t('Installed :time', {
                            time: formatDateTime(extension.installed_at),
                        })
                    }}
                </p>
                <p v-if="extension.devices">
                    {{
                        $t('Devices: :count', {
                            count: String(extension.devices),
                        })
                    }}
                    <template v-if="extension.failing">
                        ·
                        {{
                            $t('not read: :count', {
                                count: String(extension.failing),
                            })
                        }}
                    </template>
                </p>
            </article>
        </template>
    </section>
</template>

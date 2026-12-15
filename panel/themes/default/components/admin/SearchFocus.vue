<script setup lang="ts">
import { onMounted, ref } from 'vue';
const missing = ref(false);
onMounted(() => {
    const key = new URLSearchParams(window.location.search).get('focus');
    if (key === null) return;
    const row = /^[a-z0-9_-]{1,255}$/i.test(key)
        ? Array.from(
              document.querySelectorAll<HTMLElement>('[data-search-key]'),
          ).find((el) => el.dataset.searchKey === key)
        : undefined;
    if (!row) {
        missing.value = true;
        return;
    }
    row.tabIndex = -1;
    row.focus({ preventScroll: true });
    row.scrollIntoView({ block: 'center' });
});
</script>
<template>
    <p
        v-if="missing"
        role="status"
        class="rounded-lg border bg-muted p-3 text-sm"
    >
        {{ $t('This result is no longer available.') }}
    </p>
</template>
<style>
[data-search-key]:focus {
    outline: 2px solid var(--ring);
    outline-offset: -2px;
    background-color: var(--accent);
}
</style>

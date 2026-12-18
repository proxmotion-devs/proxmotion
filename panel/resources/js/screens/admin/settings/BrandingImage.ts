import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { destroy, store } from '@/routes/admin/settings/branding';

/**
 * One uploaded image of Panel settings > Branding (docs/adr/0053), uploaded
 * at once when chosen, outside the page's form.
 */
export type BrandingImageProps = {
    image: 'logo' | 'logo_dark' | 'favicon';
    /** English keys, translated here. */
    label: string;
    hint: string;
    /** The image in use, or null. */
    url: string | null;
    /** Shown on a dark background, e.g. the dark-mode logo. */
    dark?: boolean;
};
export function useBrandingImage(props: Readonly<BrandingImageProps>) {
    const input = ref<HTMLInputElement>();
    const processing = ref(false);
    const error = ref<string | null>(null);

    // preserveState: the page's form may hold unsaved changes; the images come from the shared props.
    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
        onSuccess: () => (error.value = null),
        onError: (errors: Record<string, string>) =>
            (error.value = errors.file ?? null),
    };

    const upload = (event: Event) => {
        const target = event.target as HTMLInputElement;
        const file = target.files?.item(0) ?? null;
        target.value = '';

        if (file !== null && !processing.value) {
            processing.value = true;
            router.post(
                store(props.image),
                { file },
                { ...options, forceFormData: true },
            );
        }
    };

    function remove() {
        if (!props.url || processing.value) return;
        processing.value = true;
        router.visit(destroy(props.image), options);
    }
    return { input, processing, error, upload, remove };
}

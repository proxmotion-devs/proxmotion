import { fields } from '../infrastructure';
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onScopeDispose, ref, watch } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import { store, test, update } from '@/routes/admin/dns-providers';

export type Provider = {
    uuid: string;
    name: string;
    driver: 'none' | 'powerdns' | 'cloudflare';
    api_url: string | null;
    server_id: string | null;
    has_api_key: boolean;
    has_api_token?: boolean;
    default_ttl?: number;
    ip_pools_count: number;
};
export type Props = { providers: Provider[] };

export function useIndex() {
    const driverOptions = computed(() => [
        {
            value: 'none' as const,
            label: trans('Record only (export by hand)'),
        },
        { value: 'powerdns' as const, label: 'PowerDNS' },
        { value: 'cloudflare' as const, label: 'Cloudflare' },
    ]);

    const dialogOpen = ref(false);
    const editing = ref<Provider | null>(null);

    const form = useForm({
        name: '',
        driver: 'powerdns' as Provider['driver'] | null,
        api_url: '',
        server_id: 'localhost',
        api_key: '',
        api_token: '',
        default_ttl: 300,
    });

    const openForm = (provider: Provider | null) => {
        editing.value = provider;
        form.clearErrors();
        form.defaults({
            name: provider?.name ?? '',
            driver: provider?.driver ?? 'powerdns',
            api_url: provider?.api_url ?? '',
            server_id: provider?.server_id ?? 'localhost',
            api_key: '',
            api_token: '',
            default_ttl: provider?.default_ttl ?? 300,
        });
        form.reset();
        dialogOpen.value = true;
    };

    watch(
        [dialogOpen, () => form.driver],
        ([open, driver]) => {
            if (!open || driver !== 'powerdns') form.api_key = '';
            if (!open || driver !== 'cloudflare') form.api_token = '';
        },
        { flush: 'sync' },
    );
    onScopeDispose(() => {
        form.api_key = '';
        form.api_token = '';
    });
    const submit = () =>
        dialogOpen.value &&
        !form.processing &&
        form
            .transform((data) =>
                data.driver === 'powerdns'
                    ? data
                    : data.driver === 'cloudflare'
                      ? {
                            name: data.name,
                            driver: data.driver,
                            api_token: data.api_token,
                            default_ttl: data.default_ttl,
                        }
                      : { name: data.name, driver: data.driver },
            )
            .submit(editing.value ? update(editing.value.uuid) : store(), {
                preserveScroll: true,
                onSuccess: () => (dialogOpen.value = false),
            });

    // Asks the DNS server, which can take a while.
    const { pending, busy, visit } = usePendingVisit();
    const runTest = (provider: Provider) =>
        provider.driver !== 'none' && visit(provider.uuid, test(provider.uuid));
    return {
        driverOptions,
        dialogOpen,
        editing,
        form: fields(form, [
            'name',
            'driver',
            'api_url',
            'server_id',
            'api_key',
            'api_token',
            'default_ttl',
        ]),
        openForm,
        submit,
        pending,
        busy,
        runTest,
    };
}

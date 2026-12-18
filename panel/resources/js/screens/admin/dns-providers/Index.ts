import { fields } from '../infrastructure';
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onScopeDispose, ref, watch } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import { store, test, update } from '@/routes/admin/dns-providers';

export type Provider = {
    uuid: string;
    name: string;
    driver: 'none' | 'powerdns';
    api_url: string | null;
    server_id: string | null;
    has_api_key: boolean;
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
    ]);

    const dialogOpen = ref(false);
    const editing = ref<Provider | null>(null);

    const form = useForm({
        name: '',
        driver: 'powerdns' as Provider['driver'] | null,
        api_url: '',
        server_id: 'localhost',
        api_key: '',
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
        });
        form.reset();
        dialogOpen.value = true;
    };

    watch(
        [dialogOpen, () => form.driver],
        ([open, driver]) => {
            if (!open || driver !== 'powerdns') form.api_key = '';
        },
        { flush: 'sync' },
    );
    onScopeDispose(() => {
        form.api_key = '';
    });
    const submit = () =>
        dialogOpen.value &&
        !form.processing &&
        form
            .transform((data) =>
                data.driver === 'powerdns'
                    ? data
                    : { name: data.name, driver: data.driver },
            )
            .submit(editing.value ? update(editing.value.uuid) : store(), {
                preserveScroll: true,
                onSuccess: () => (dialogOpen.value = false),
            });

    // Asks the DNS server, which can take a while.
    const { pending, busy, visit } = usePendingVisit();
    const runTest = (provider: Provider) =>
        provider.driver === 'powerdns' &&
        visit(provider.uuid, test(provider.uuid));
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
        ]),
        openForm,
        submit,
        pending,
        busy,
        runTest,
    };
}

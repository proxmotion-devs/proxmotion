import { fields } from '../infrastructure';
import { useForm } from '@inertiajs/vue3';
import { computed, watch, type Ref } from 'vue';
import { trans } from 'laravel-vue-i18n';
import { optionalNumber } from '@/lib/forms';
import type { OptionalNumber } from '@/lib/forms';
import { store, update } from '@/routes/admin/ip-pools';
import { NETWORK_MODELS } from '@/types/admin';
import type {
    IpPool,
    LocationOption,
    NetworkModel,
    Option,
} from '@/types/admin';

export type IpPoolEditorProps = {
    pool: IpPool | null;
    locations: LocationOption[];
    dnsProviders: Option[];
};
export function useIpPoolEditor(
    props: Readonly<IpPoolEditorProps>,
    open: Ref<boolean>,
) {
    const form = useForm({
        location: null as string | null,
        name: '',
        version: 4 as 4 | 6,
        network_model: 'bridged' as NetworkModel | null,
        network: '',
        gateway: '',
        bridge: 'vmbr0',
        vlan_tag: '' as OptionalNumber,
        nameservers: '',
        is_active: true,
        isolate_guests: false,
        dns_provider: '' as string | null,
        reverse_zone: '',
        rdns_require_forward: false,
        add_mode: 'list' as 'list' | 'network' | 'none' | null,
        addresses: '',
    });

    const addModeOptions = computed(() =>
        [
            {
                value: 'list' as const,
                label: trans('Only the addresses I list'),
            },
            {
                value: 'network' as const,
                label: trans('Every address of the network'),
            },
            { value: 'none' as const, label: trans('None for now') },
        ].filter((option) => option.value !== 'network' || form.version === 4),
    );

    const locationOptions = computed(() =>
        props.locations.map((location) => ({
            value: location.uuid,
            label: location.name,
        })),
    );
    const modelOptions = computed(() =>
        NETWORK_MODELS.map((model) => ({
            value: model.value,
            label: trans(model.label),
        })),
    );
    const versionOptions = [
        { value: 4 as const, label: 'IPv4' },
        { value: 6 as const, label: 'IPv6' },
    ];

    watch(
        [open, () => props.pool?.uuid],
        ([isOpen]) => {
            if (!isOpen) {
                return;
            }

            const pool = props.pool;

            form.clearErrors();
            form.defaults({
                location:
                    pool?.location.uuid ?? props.locations[0]?.uuid ?? null,
                name: pool?.name ?? '',
                version: pool?.version ?? 4,
                network_model: pool?.network_model ?? 'bridged',
                network: pool?.network ?? '',
                gateway: pool?.gateway ?? '',
                bridge: pool?.bridge ?? 'vmbr0',
                vlan_tag: pool?.vlan_tag ?? '',
                nameservers: pool?.nameservers.join('\n') ?? '',
                is_active: pool?.is_active ?? true,
                isolate_guests: pool?.isolate_guests ?? false,
                dns_provider: pool?.dns_provider ?? '',
                reverse_zone: pool?.reverse_zone ?? '',
                rdns_require_forward: pool?.rdns_require_forward ?? false,
                add_mode: 'list',
                addresses: '',
            });
            form.reset();
        },
        { immediate: true, flush: 'sync' },
    );
    watch(
        () => form.version,
        (version) => {
            if (version === 6 && form.add_mode === 'network')
                form.add_mode = 'list';
        },
        { flush: 'sync' },
    );

    const nameserverErrors = computed(() =>
        Object.entries(form.errors)
            .filter(([key]) => key.startsWith('nameservers'))
            .map(([, message]) => message)
            .join(' '),
    );

    const submit = () => {
        if (!open.value || form.processing) return;
        if (!props.pool && form.version === 6 && form.add_mode === 'network') {
            form.add_mode = 'list';
            return;
        }
        form.transform((data) => ({
            ...data,
            ...(props.pool
                ? {
                      location: props.pool.location.uuid,
                      version: props.pool.version,
                      network: props.pool.network,
                  }
                : {}),
            addresses:
                !props.pool && data.add_mode === 'list' ? data.addresses : '',
            vlan_tag: optionalNumber(data.vlan_tag),
            nameservers: data.nameservers
                .split(/[\s,]+/)
                .map((ip) => ip.trim())
                .filter(Boolean),
        })).submit(props.pool ? update(props.pool.uuid) : store(), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };

    return {
        form: fields(form, [
            'location',
            'name',
            'version',
            'network_model',
            'network',
            'gateway',
            'bridge',
            'vlan_tag',
            'nameservers',
            'is_active',
            'isolate_guests',
            'dns_provider',
            'reverse_zone',
            'rdns_require_forward',
            'add_mode',
            'addresses',
        ]),
        locationOptions,
        modelOptions,
        versionOptions,
        addModeOptions,
        nameserverErrors,
        submit,
    };
}

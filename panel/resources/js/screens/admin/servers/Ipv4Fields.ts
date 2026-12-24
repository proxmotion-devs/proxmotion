import { trans } from 'laravel-vue-i18n';
import { type Ref, computed, ref, watch } from 'vue';
import type { Ipv4PoolOption, NetworkModel } from '@/types/admin';
export type Ipv4FieldsProps = {
    pools: Ipv4PoolOption[];
    location: string | null;
    networkModel: NetworkModel | null;
    /** How many IPv4 addresses the server gets. */
    count: number;
    errors: Record<string, string>;
};
export function useServerIpv4(
    props: Readonly<Ipv4FieldsProps>,
    pool: Ref<string>,
    addresses: Ref<string[]>,
) {
    const search = ref('');

    const usablePools = computed(() =>
        props.pools.filter(
            (candidate) =>
                candidate.location === props.location &&
                candidate.network_model === props.networkModel,
        ),
    );

    // "" = the first pool of the location with room for the server's addresses.
    const poolOptions = computed(() => [
        { value: '', label: trans('Automatic (first pool with room)') },
        ...usablePools.value.map((candidate) => ({
            value: candidate.value,
            disabled: candidate.free === 0,
            label: trans(':pool — :free free', {
                pool: candidate.label,
                free: String(candidate.free),
            }),
        })),
    ]);

    const chosenPool = computed(() =>
        usablePools.value.find((candidate) => candidate.value === pool.value),
    );

    watch(
        poolOptions,
        (options) => {
            const current = options.find(
                (option) => option.value === pool.value,
            );

            if (
                current === undefined ||
                ('disabled' in current && current.disabled)
            ) {
                pool.value = '';
            }
        },
        { immediate: true },
    );

    // Addresses belong to the chosen pool and never exceed what the server gets.
    watch(
        () => [pool.value, props.count] as const,
        ([, count]) => {
            const free = chosenPool.value
                ? usablePools.value.flatMap((candidate) => candidate.addresses)
                : [];
            const kept =
                addresses.value.length > 0 &&
                !chosenPool.value?.addresses.includes(addresses.value[0])
                    ? []
                    : addresses.value
                          .filter((address) => free.includes(address))
                          .slice(0, Math.max(count, 0));

            if (kept.length !== addresses.value.length) {
                addresses.value = kept;
            }
        },
    );

    const shown = computed(() => {
        const term = search.value.trim();
        const free = chosenPool.value
            ? usablePools.value.flatMap((candidate) => candidate.addresses)
            : [];

        return term === ''
            ? free
            : free.filter((address) => address.includes(term));
    });

    const addressLabel = (address: string) => {
        const candidate = usablePools.value.find((item) =>
            item.addresses.includes(address),
        );
        if (!candidate?.bridge) return '';
        const primaryPool =
            usablePools.value.find((item) =>
                item.addresses.includes(addresses.value[0] ?? ''),
            ) ?? chosenPool.value;
        const key = (item: Ipv4PoolOption) =>
            `${item.bridge}|${item.vlan_tag ?? ''}`;
        const networks = primaryPool ? [key(primaryPool)] : [];
        addresses.value.forEach((selected) => {
            const owner = usablePools.value.find((item) =>
                item.addresses.includes(selected),
            );
            if (owner && !networks.includes(key(owner)))
                networks.push(key(owner));
        });
        const index = networks.includes(key(candidate))
            ? networks.indexOf(key(candidate))
            : networks.length;
        const vlan =
            candidate.vlan_tag == null
                ? trans('Untagged')
                : trans('VLAN :tag', { tag: String(candidate.vlan_tag) });
        return `net${index} · ${candidate.bridge} · ${vlan}`;
    };
    const canChoose = (address: string) =>
        addresses.value.length > 0 ||
        (chosenPool.value?.addresses.includes(address) ?? false);

    const toggle = (address: string, value: boolean | 'indeterminate') => {
        addresses.value =
            value === true
                ? [...addresses.value, address]
                : addresses.value.filter((chosen) => chosen !== address);
    };

    const full = computed(() => addresses.value.length >= props.count);

    const addressError = computed(
        () =>
            props.errors.ipv4_addresses ??
            Object.entries(props.errors).find(([key]) =>
                key.startsWith('ipv4_addresses.'),
            )?.[1],
    );

    return {
        search,
        poolOptions,
        chosenPool,
        shown,
        toggle,
        full,
        addressError,
        addressLabel,
        canChoose,
    };
}

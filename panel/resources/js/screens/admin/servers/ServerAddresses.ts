import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import type {
    AddressPoolOption,
    RefusedPool,
    ServerAddress,
} from '@/types/admin';
import { addresses as action } from '@/routes/admin/servers';
export type ServerAddressesProps = {
    server: string;
    addresses: ServerAddress[];
    pools: AddressPoolOption[];
    /** The location's pools the server cannot use, with why. */
    refused?: RefusedPool[];
    /** Why the anti-spoofing filters cannot work on this cluster. */
    firewallNote?: string | null;
    /** The guest agent cannot configure the address now: the VM is off or the agent is silent. */
    guest?: 'stopped' | 'silent' | null;
    disabled?: boolean;
};
/** One address after the change, for the preview. */
export type AddressPreview = {
    key: string;
    label: string;
    state: 'kept' | 'added' | 'removed';
    primary: boolean;
};
/**
 * Edit a server's addresses in one change (docs/adr/0028): remove some, add
 * the next free or a specific address of a pool on the server's network, and
 * choose the primary of each IP version: an address the server keeps (a swap)
 * or one being added (with the old one removed, a replacement).
 */
export function useServerAddresses(props: Readonly<ServerAddressesProps>) {
    const server = props.server;
    const blocked = () => props.disabled || props.server !== server;

    type Version = 4 | 6;
    type Row = {
        /** Stable while rows are added and removed; "row:<id>" chooses it as the primary. */
        id: number;
        ip_version: Version;
        pool: string;
        specific: boolean;
        address: string;
    };

    const ROW = 'row:';

    const open = ref(false);
    const removed = ref<string[]>([]);
    /** Per version: an address the server keeps, or "row:<id>" of an added one. */
    const primary = ref<Record<Version, string | null>>({ 4: null, 6: null });
    const rows = ref<Row[]>([]);
    let nextRowId = 1;

    const form = useForm({
        add: [] as {
            ip_version: Version;
            pool: string | null;
            address: string | null;
            primary: boolean;
        }[],
        remove: [] as string[],
        primary_ipv4: null as string | null,
        primary_ipv6: null as string | null,
    });

    const VERSIONS: Version[] = [4, 6];

    const currentPrimary = (version: Version) =>
        props.addresses.find(
            (address) => address.version === version && address.primary,
        )?.address ?? null;

    const poolVersions = computed(() =>
        VERSIONS.filter((version) =>
            props.pools.some((pool) => pool.version === version),
        ),
    );
    const versionOptions = computed(() =>
        poolVersions.value.map((version) => ({
            value: String(version),
            label: `IPv${version}`,
        })),
    );
    const cardLabel = (pool: AddressPoolOption) => {
        if (!pool.bridge) return pool.label;
        const used = new Map<string, number>();
        const key = (candidate: AddressPoolOption) =>
            `${candidate.bridge}|${candidate.vlan_tag ?? ''}`;
        props.pools.forEach((candidate) => {
            if (typeof candidate.card === 'number')
                used.set(key(candidate), candidate.card);
        });
        for (const row of rows.value) {
            const candidate = props.pools.find(
                (item) => item.value === row.pool,
            );
            if (candidate && !used.has(key(candidate))) {
                const index =
                    [0, 1, 2, 3].find(
                        (number) => ![...used.values()].includes(number),
                    ) ?? 4;
                used.set(key(candidate), index);
            }
        }
        const index =
            used.get(key(pool)) ??
            [0, 1, 2, 3].find(
                (number) => ![...used.values()].includes(number),
            ) ??
            4;
        const vlan =
            pool.vlan_tag == null
                ? trans('Untagged')
                : trans('VLAN :tag', { tag: String(pool.vlan_tag) });
        return `${pool.label} · net${index} · ${pool.bridge} · ${vlan}`;
    };
    const poolOptions = (version: Version) => [
        { value: '', label: trans('Any pool of this network') },
        ...props.pools
            .filter((pool) => pool.version === version)
            .map((pool) => ({
                value: pool.value,
                label:
                    pool.free === null
                        ? cardLabel(pool)
                        : trans(':pool, :count free', {
                              pool: cardLabel(pool),
                              count: String(pool.free),
                          }),
            })),
    ];
    const freeAddresses = (row: Row) =>
        props.pools
            .filter(
                (pool) =>
                    pool.version === row.ip_version &&
                    (row.pool === '' || pool.value === row.pool),
            )
            .flatMap((pool) => pool.addresses);

    /** What the server would have of a version: the addresses it keeps and those being added. */
    const primaryOptions = (version: Version) => [
        ...props.addresses
            .filter(
                (address) =>
                    address.version === version &&
                    !removed.value.includes(address.address),
            )
            .map((address) => ({
                value: address.address,
                label: address.address,
            })),
        ...rows.value
            .filter((row) => row.ip_version === version)
            .map((row) => ({
                value: `${ROW}${row.id}`,
                label:
                    row.specific && row.address.trim() !== ''
                        ? trans(':address (added)', {
                              address: row.address.trim(),
                          })
                        : trans('Next free address (added)'),
            })),
    ];

    const versionsShown = computed(() =>
        VERSIONS.filter(
            (version) =>
                props.addresses.some(
                    (address) => address.version === version,
                ) || rows.value.some((row) => row.ip_version === version),
        ),
    );

    /** A removed primary needs another one of its version. */
    const missingPrimary = (version: Version) => {
        const chosen = primary.value[version];

        return (
            chosen === null ||
            !primaryOptions(version).some((option) => option.value === chosen)
        );
    };

    const toggleRemove = (address: string) => {
        removed.value = removed.value.includes(address)
            ? removed.value.filter((other) => other !== address)
            : [...removed.value, address];
    };

    /** IPv4 pools without a free address; IPv6 pools make addresses on demand. */
    const exhausted = computed(() =>
        props.pools.filter((pool) => pool.free === 0),
    );
    const canAdd = computed(() => props.pools.length > exhausted.value.length);

    const addRow = (address?: string) => {
        const version: Version = address?.includes(':')
            ? 6
            : address
              ? 4
              : (VERSIONS.find((candidate) =>
                    props.pools.some(
                        (pool) => pool.version === candidate && pool.free !== 0,
                    ),
                ) ?? 4);
        const id = nextRowId++;

        rows.value.push({
            id,
            ip_version: version,
            pool: '',
            specific: typeof address === 'string',
            address: address ?? '',
        });

        // The first address of a version is its primary.
        if (currentPrimary(version) === null && primary.value[version] === null)
            primary.value[version] = `${ROW}${id}`;
    };

    /** A row that leaves its version is no longer its primary. */
    const unchoose = (row: Row) => {
        if (primary.value[row.ip_version] === `${ROW}${row.id}`) {
            const other = rows.value.find(
                (candidate) =>
                    candidate.id !== row.id &&
                    candidate.ip_version === row.ip_version,
            );
            primary.value[row.ip_version] =
                currentPrimary(row.ip_version) ??
                (other ? `${ROW}${other.id}` : null);
        }
    };

    const removeRow = (row: Row) => {
        unchoose(row);
        rows.value = rows.value.filter((other) => other.id !== row.id);
    };

    const setVersion = (row: Row, value: string | null) => {
        unchoose(row);
        row.ip_version = value === '6' ? 6 : 4;
        row.pool = '';
        row.address = '';
        if (primary.value[row.ip_version] === null)
            primary.value[row.ip_version] = `${ROW}${row.id}`;
    };

    /** With an address (seen inside the server), a row for exactly that one. */
    const openDialog = (address?: string) => {
        form.clearErrors();
        removed.value = [];
        rows.value = [];
        primary.value = { 4: currentPrimary(4), 6: currentPrimary(6) };
        if (typeof address === 'string') addRow(address);
        // Nothing to edit yet: start with the address the server is missing.
        else if (props.addresses.length === 0 && canAdd.value) addRow();
        open.value = true;
    };

    const preview = computed((): AddressPreview[] => {
        const chosen = Object.values(primary.value);

        return [
            ...props.addresses.map((address) => ({
                key: address.address,
                label: address.address,
                state: removed.value.includes(address.address)
                    ? ('removed' as const)
                    : ('kept' as const),
                primary:
                    chosen.includes(address.address) &&
                    !removed.value.includes(address.address),
            })),
            ...rows.value.map((row) => ({
                key: `${ROW}${row.id}`,
                label:
                    row.specific && row.address.trim() !== ''
                        ? row.address.trim()
                        : trans('Next free IPv:version address', {
                              version: String(row.ip_version),
                          }),
                state: 'added' as const,
                primary: chosen.includes(`${ROW}${row.id}`),
            })),
        ];
    });

    /** Why the button does nothing, as an English key; null while it works. */
    const blockedReason = computed((): string | null =>
        props.disabled
            ? 'Addresses can be changed once the running task has ended and the VM is where the panel recorded it.'
            : props.addresses.length === 0 && !canAdd.value
              ? 'No pool of the location can give this server an address.'
              : null,
    );

    const changed = computed(
        () =>
            removed.value.length > 0 ||
            rows.value.length > 0 ||
            VERSIONS.some(
                (version) => primary.value[version] !== currentPrimary(version),
            ),
    );

    const submit = () => {
        if (blocked() || form.processing) return;
        if (!changed.value) {
            open.value = false;

            return;
        }

        const primaryFor = (version: Version) => {
            const chosen = primary.value[version];

            return chosen !== currentPrimary(version) &&
                !chosen?.startsWith(ROW)
                ? chosen
                : null;
        };

        form.add = rows.value.map((row) => ({
            ip_version: row.ip_version,
            pool: row.pool === '' ? null : row.pool,
            address: row.specific ? row.address.trim() || null : null,
            primary: primary.value[row.ip_version] === `${ROW}${row.id}`,
        }));
        form.remove = [...removed.value];
        form.primary_ipv4 = primaryFor(4);
        form.primary_ipv6 = primaryFor(6);

        form.submit(action(server), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    };

    // The server reports rule failures under "addresses" and rows as "add.<n>.…".
    const errors = computed(
        () => form.errors as Record<string, string | undefined>,
    );

    const rowError = (index: number) =>
        errors.value[`add.${index}.address`] ??
        errors.value[`add.${index}.pool`];

    return {
        open,
        removed,
        primary,
        rows,
        form,
        currentPrimary,
        versionOptions,
        poolOptions,
        freeAddresses,
        primaryOptions,
        versionsShown,
        missingPrimary,
        toggleRemove,
        addRow,
        removeRow,
        setVersion,
        openDialog,
        changed,
        exhausted,
        canAdd,
        preview,
        blockedReason,
        submit,
        errors,
        rowError,
    };
}

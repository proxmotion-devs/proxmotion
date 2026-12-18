import { fields } from '../../infrastructure';
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch, onScopeDispose } from 'vue';
import { preview, store } from '@/routes/admin/server-batches';

const resourceFields = [
    { key: 'cpu_cores', label: 'vCPU', min: 1, max: 512, initial: 1 },
    {
        key: 'memory_mib',
        label: 'Memory (MiB)',
        min: 128,
        max: 4194304,
        initial: 1024,
    },
    { key: 'disk_gib', label: 'Disk (GiB)', min: 1, max: 65536, initial: 20 },
    { key: 'ipv4_count', label: 'IPv4 addresses', min: 0, max: 64, initial: 1 },
    { key: 'ipv6_count', label: 'IPv6 addresses', min: 0, max: 64, initial: 0 },
] as const;

export type ResourceField = (typeof resourceFields)[number]['key'];

export type Option = { value: string; label: string };
export type Capacity = {
    ipv4Free: number;
    ipv4Placeable: number;
    ipv4Fits: number | null;
    ipv6Free: number | null;
    ipv6Fits: number | null;
    placementProblem: string | null;
};
export type PackageOption = Option & {
    networks: string[];
    templates: string[];
    cpu: number;
    memory: number;
    disk: number;
    ipv4: number;
    ipv6: number;
};
export type Props = {
    requestUuid: string;
    maxQuantity: number;
    locations: (Option & { disabled: boolean })[];
    packages: PackageOption[];
    templates: Option[];
    recent: { uuid: string; quantity: number; createdAt: string | null }[];
    initial: Partial<
        Record<
            | 'location'
            | 'package'
            | 'os_template'
            | 'network_model'
            | 'resource_mode'
            | ResourceField,
            string
        >
    >;
};

export function useCreate(props: Readonly<Props>) {
    const initialCustom = props.initial.resource_mode === 'custom';
    const customNetworks = ['bridged', 'routed'];
    const initialPackage = props.packages.find(
        ({ value }) => value === props.initial.package,
    );
    const initialTemplate = props.templates.find(
        ({ value }) => value === props.initial.os_template,
    );
    const initialNetworks = initialCustom
        ? customNetworks
        : (initialPackage?.networks ?? []);
    const initialResources = Object.fromEntries(
        resourceFields.map(({ key, initial }) => [
            key,
            Number(props.initial[key] ?? initial),
        ]),
    ) as Record<ResourceField, number | string>;
    const form = useForm({
        ...initialResources,
        resource_mode: (initialCustom ? 'custom' : 'package') as
            | 'custom'
            | 'package',
        request_uuid: props.requestUuid,
        location:
            props.locations.find(
                ({ value, disabled }) =>
                    !disabled && value === props.initial.location,
            )?.value ?? null,
        package: initialPackage?.value ?? null,
        os_template:
            initialTemplate &&
            (initialCustom ||
                !initialPackage?.templates.length ||
                initialPackage.templates.includes(initialTemplate.value))
                ? initialTemplate.value
                : null,
        network_model:
            initialNetworks.find(
                (value) => value === props.initial.network_model,
            ) ??
            initialNetworks[0] ??
            null,
        quantity: 2 as number | string,
    });

    const locationOptions = computed(() =>
        props.locations.map((location) => ({
            ...location,
            label: location.disabled
                ? trans(':location — hostname template missing', {
                      location: location.label,
                  })
                : location.label,
        })),
    );

    const custom = computed(() => form.resource_mode === 'custom');
    const selected = computed(() =>
        custom.value
            ? undefined
            : props.packages.find((pkg) => pkg.value === form.package),
    );
    const resources = computed(() =>
        custom.value
            ? {
                  cpu: Number(form.cpu_cores),
                  memory: Number(form.memory_mib),
                  disk: Number(form.disk_gib) * 1024,
                  ipv4: Number(form.ipv4_count),
                  ipv6: Number(form.ipv6_count),
              }
            : selected.value,
    );
    const summary = computed(() => {
        const spec = resources.value;
        if (!spec) {
            return [];
        }
        return [
            { label: 'Per server', quantity: 1 },
            { label: 'Batch total', quantity: Number(form.quantity) },
        ].map(({ label, quantity }) => ({
            label,
            values: {
                cpu: String(spec.cpu * quantity),
                memory: String(spec.memory * quantity),
                disk: String((spec.disk * quantity) / 1024),
                ipv4: String(spec.ipv4 * quantity),
                ipv6: String(spec.ipv6 * quantity),
            },
        }));
    });
    const templates = computed(() =>
        props.templates.filter(
            (template) =>
                !selected.value?.templates.length ||
                selected.value.templates.includes(template.value),
        ),
    );
    const networks = computed(() =>
        (custom.value ? customNetworks : (selected.value?.networks ?? [])).map(
            (value) => ({
                value,
                label: trans(
                    value === 'bridged'
                        ? 'Bridged public IP'
                        : 'Routed / failover IP',
                ),
            }),
        ),
    );

    watch([custom, selected], () => {
        form.clearErrors();
        if (!templates.value.some(({ value }) => value === form.os_template)) {
            form.os_template = null;
        }
        if (!networks.value.some(({ value }) => value === form.network_model)) {
            form.network_model = networks.value[0]?.value ?? null;
        }
    });

    const validQuantity = computed(() => {
        const quantity = Number(form.quantity);
        return (
            Number.isInteger(quantity) &&
            quantity >= 2 &&
            quantity <= props.maxQuantity
        );
    });

    const reviewOpen = ref(false);
    const capacity = ref<Capacity | null>(null);
    const checking = ref(false);
    const previewFailed = ref(false);
    const partial = computed(
        () =>
            capacity.value !== null &&
            (capacity.value.placementProblem !== null ||
                (capacity.value.ipv4Fits !== null &&
                    capacity.value.ipv4Fits < Number(form.quantity)) ||
                (capacity.value.ipv6Fits !== null &&
                    capacity.value.ipv6Fits < Number(form.quantity))),
    );
    const canReview = computed(
        () =>
            !form.processing &&
            !checking.value &&
            form.location &&
            (custom.value || form.package) &&
            form.os_template &&
            form.network_model &&
            validQuantity.value,
    );
    // A preview authorizes only the exact values that were reviewed.
    let request: AbortController | undefined;
    function invalidate() {
        request?.abort();
        request = undefined;
        checking.value = false;
        capacity.value = null;
        previewFailed.value = false;
        reviewOpen.value = false;
    }
    watch(() => form.data(), invalidate, { deep: true, flush: 'sync' });
    watch(
        reviewOpen,
        (open) => {
            if (!open) invalidate();
        },
        { flush: 'sync' },
    );
    onScopeDispose(invalidate);
    const review = async () => {
        if (!canReview.value) {
            return;
        }

        const current = new AbortController();
        request = current;
        form.clearErrors();
        capacity.value = null;
        previewFailed.value = false;
        checking.value = true;
        reviewOpen.value = true;

        try {
            const response = await fetch(preview({ query: form.data() }).url, {
                signal: current.signal,
                headers: { Accept: 'application/json' },
            });
            if (response.status === 422) {
                const { errors } = (await response.json()) as {
                    errors: Partial<
                        Record<keyof ReturnType<typeof form.data>, string[]>
                    >;
                };
                if (current.signal.aborted) return;
                form.setError(
                    Object.fromEntries(
                        Object.entries(errors).map(([field, messages]) => [
                            field,
                            messages[0],
                        ]),
                    ),
                );
                reviewOpen.value = false;
                return;
            }
            if (!response.ok) {
                throw new Error();
            }
            const result = (await response.json()) as Capacity;
            if (!current.signal.aborted) capacity.value = result;
        } catch {
            if (!current.signal.aborted) previewFailed.value = true;
        } finally {
            if (request === current) {
                request = undefined;
                checking.value = false;
            }
        }
    };
    const submit = () => {
        if (!reviewOpen.value || !canReview.value || !capacity.value) {
            return;
        }

        reviewOpen.value = false;
        form.post(store().url);
    };
    return {
        resourceFields,
        form: fields(form, [
            'resource_mode',
            'location',
            'package',
            'os_template',
            'network_model',
            'quantity',
            ...resourceFields.map((field) => field.key),
        ]),
        locationOptions,
        custom,
        resources,
        summary,
        templates,
        networks,
        reviewOpen,
        capacity,
        checking,
        previewFailed,
        partial,
        canReview,
        review,
        submit,
    };
}

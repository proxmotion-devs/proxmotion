import { fields } from '../infrastructure';
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, onScopeDispose, onMounted, ref, watch } from 'vue';
import { formatMib } from '@/lib/format';
import { optionalNumber } from '@/lib/forms';
import { hostnameExample } from '@/lib/hostnames';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import {
    firstStepWithError,
    makesTestServer,
    packageAllowing,
    templatesFor,
    WIZARD_STEPS,
} from '@/lib/serverWizard';
import { store } from '@/routes/admin/servers';
import { containerTemplates } from '@/routes/admin/nodes';
import { NETWORK_MODELS } from '@/types/admin';
import type { OsIcon } from '@/lib/osIcons';
import type {
    Ipv4PoolOption,
    NetworkModel,
    Option,
    OrderedAppOption,
    PackageOption,
    PlacementGroupOption,
    PlacementNode,
    NewServerResources,
} from '@/types/admin';

export type Props = {
    billingSystems: Option[];
    /** With a hostname template, the hostname may stay empty (docs/adr/0031). */
    locations: (Option & { code: string; hostname_template: string | null })[];
    packages: PackageOption[];
    placementGroups: PlacementGroupOption[];
    ipv4Pools: Ipv4PoolOption[];
    /** Inactive ones make a test server without a billing system (docs/adr/0024 §8). */
    osTemplates: (Option & { active: boolean; icon?: OsIcon })[];
    /** Preselected by ?os_template= (a template checked without a running server). */
    selectedOsTemplate?: string | null;
    apps: OrderedAppOption[];
    nodes: (PlacementNode & { lxc_enabled?: boolean })[];
};

export function useCreate(props: Readonly<Props>) {
    // A preselected template (?os_template=) must survive: start with a package that allows it, else a custom server (docs/adr/0040).
    const startPackage = props.selectedOsTemplate
        ? packageAllowing(props.packages, props.selectedOsTemplate)
        : props.packages[0]?.value;

    const form = useForm({
        // "package": its resources, placed automatically; "custom": entered and placed by hand.
        resource_mode: (startPackage !== undefined ? 'package' : 'custom') as
            | 'package'
            | 'custom',
        location: props.locations[0]?.value ?? null,
        package: startPackage ?? '',
        placement: 'group' as 'group' | 'node' | null,
        placement_group: null as string | null,
        node: null as string | null,
        storage: '',
        lxc_template: null as string | null,
        resources: {
            cpu_cores: 1,
            memory_mib: 1024,
            disk_gib: 20,
            ipv4_count: 1,
            ipv6_count: 0,
            port_speed_mbps: '',
            traffic_gb: '',
            cpu_limit: '',
            cpu_units: '',
            disk_mb_s: '',
            disk_iops: '',
            snapshot_slots: 0,
            backup_slots: 0,
        } as NewServerResources,
        os_template:
            props.selectedOsTemplate ?? props.osTemplates[0]?.value ?? null,
        app: '',
        app_inputs: {} as Record<string, string | number | boolean>,
        network_model: null as NetworkModel | null,
        ipv4_pool: '',
        ipv4_addresses: [] as string[],
        hostname: '',
        root_password: '',
        ssh_keys: '',
        billing_system: '' as string | null,
        external_id: '',
        external_client_id: '',
    });

    const clearCredentials = () => {
        form.root_password = '';
        form.ssh_keys = '';
        form.app_inputs = {};
    };
    onScopeDispose(clearCredentials);
    const lxc = ref(false);
    watch(lxc, clearCredentials);
    const lxcTemplates = ref<Option[]>([]);
    const templatesLoading = ref(false);
    const templatesFailed = ref(false);
    const reloadTemplates = ref(0);

    watch(
        [lxc, () => form.node, reloadTemplates],
        async ([enabled, node], _, onCleanup) => {
            const controller = new AbortController();
            onCleanup(() => controller.abort());
            lxcTemplates.value = [];
            templatesFailed.value = false;
            templatesLoading.value = enabled && node !== null;
            form.lxc_template = null;
            if (!enabled || node === null) {
                return;
            }

            try {
                const response = await fetch(containerTemplates(node).url, {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });
                if (!response.ok) {
                    throw new Error('LXC template request failed');
                }
                const options: Option[] = await response.json();
                if (!controller.signal.aborted) {
                    lxcTemplates.value = options;
                }
            } catch {
                if (!controller.signal.aborted) {
                    templatesFailed.value = true;
                }
            } finally {
                if (!controller.signal.aborted) {
                    templatesLoading.value = false;
                }
            }
        },
    );
    const nodes = computed(() =>
        props.nodes
            .filter(
                (node) =>
                    !lxc.value ||
                    (node.lxc_enabled && node.online && !node.maintenance),
            )
            .map((node) => ({
                ...node,
                storages: node.storages.filter(
                    (storage) =>
                        storage.content?.includes(
                            lxc.value ? 'rootdir' : 'images',
                        ) ?? !lxc.value,
                ),
            })),
    );

    watch(lxc, (enabled) => {
        form.node = null;
        form.storage = '';
        if (enabled) {
            form.resource_mode = 'custom';
            form.placement = 'node';
            form.resources.ipv4_count = 1;
            form.resources.ipv6_count = 0;
            form.ipv4_addresses = [];
            form.app = '';
            form.app_inputs = {};
            form.billing_system = '';
            form.external_id = '';
            form.external_client_id = '';
        }
    });

    // The watchers below fill in a template and network model from the first
    // choices; what is there once the wizard shows counts as unchanged.
    onMounted(() => form.defaults());
    useUnsavedChanges(() => form.isDirty);

    const errors = computed(() => form.errors as Record<string, string>);

    const step = ref(0);
    // The furthest step reached; the step list links back to any of them.
    const reached = ref(0);
    const last = WIZARD_STEPS.length - 1;

    const custom = computed(() => form.resource_mode === 'custom');

    const modes = computed(() => [
        {
            value: 'package' as const,
            label: trans('Package (resources and placement from the package)'),
        },
        {
            value: 'custom' as const,
            label: trans('Custom (enter resources, choose a group or node)'),
        },
    ]);

    const chosenLocation = computed(() =>
        props.locations.find((location) => location.value === form.location),
    );

    // Without a hostname, the server is named from its location's template (docs/adr/0031).
    const hostnameTemplate = computed(
        () => chosenLocation.value?.hostname_template ?? '',
    );

    const generatedHostname = computed(() =>
        hostnameTemplate.value === ''
            ? ''
            : hostnameExample(
                  hostnameTemplate.value,
                  chosenLocation.value?.code ?? '',
              ),
    );

    const chosenPackage = computed(() =>
        custom.value
            ? undefined
            : props.packages.find((pkg) => pkg.value === form.package),
    );

    // The templates the chosen package's servers may use (docs/adr/0040).
    const allowedOsTemplates = computed(() =>
        templatesFor(props.osTemplates, chosenPackage.value),
    );

    const osIcon = computed(
        () =>
            allowedOsTemplates.value.find(
                (option) => option.value === form.os_template,
            )?.icon ?? null,
    );

    // Choosing a package that does not allow the selected template moves to one it does.
    watch(
        allowedOsTemplates,
        (templates) => {
            if (
                !templates.some((option) => option.value === form.os_template)
            ) {
                form.os_template = templates[0]?.value ?? null;
            }
        },
        { immediate: true },
    );

    // Packages limit the network models; without one any model goes (NAT comes later).
    const modelOptions = computed(() => {
        const allowed = lxc.value
            ? ['bridged']
            : (chosenPackage.value?.network_models ??
              NETWORK_MODELS.map((model) => model.value));

        return NETWORK_MODELS.filter(
            (model) => allowed.includes(model.value) && model.value !== 'nat',
        ).map((model) => ({ value: model.value, label: trans(model.label) }));
    });

    watch(
        modelOptions,
        (options) => {
            if (
                !options.some((option) => option.value === form.network_model)
            ) {
                form.network_model = options[0]?.value ?? null;
            }
        },
        { immediate: true },
    );

    // The resources the server gets: the package's, or those entered.
    const resources = computed<NewServerResources>(() => {
        const pkg = chosenPackage.value;

        return pkg
            ? {
                  cpu_cores: pkg.cpu_cores,
                  memory_mib: pkg.memory_mib,
                  disk_gib: pkg.disk_gib,
                  ipv4_count: pkg.ipv4_count,
                  ipv6_count: pkg.ipv6_count,
                  port_speed_mbps: pkg.port_speed_mbps ?? '',
                  traffic_gb: pkg.traffic_gb ?? '',
                  cpu_limit: pkg.cpu_limit ?? '',
                  cpu_units: pkg.cpu_units ?? '',
                  disk_mb_s: pkg.disk_mb_s ?? '',
                  disk_iops: pkg.disk_iops ?? '',
                  snapshot_slots: pkg.snapshot_slots,
                  backup_slots: pkg.backup_slots,
              }
            : form.resources;
    });

    const size = computed(() => ({
        cpu_cores: Number(resources.value.cpu_cores) || 0,
        memory_mib: Number(resources.value.memory_mib) || 0,
        disk_mib: (Number(resources.value.disk_gib) || 0) * 1024,
    }));

    const ipv4Count = computed(() => Number(resources.value.ipv4_count) || 0);

    // "" = none: the server belongs to no billing system and has no billing ids.
    const billingSystemOptions = computed(() => [
        { value: '', label: trans('None') },
        ...props.billingSystems,
    ]);

    // An inactive template is tried on a test server: no billing system, no billing ids.
    const testServer = computed(() =>
        makesTestServer(props.osTemplates, form.os_template),
    );

    watch(testServer, (test) => {
        if (test) {
            form.billing_system = '';
            form.external_id = '';
            form.external_client_id = '';
        }
    });

    const missing = computed(
        () =>
            props.locations.length === 0 ||
            (!lxc.value && props.osTemplates.length === 0),
    );

    // What a step needs before the next one opens; the server checks the rest.
    const complete = computed<boolean[]>(() => [
        form.location !== null,
        custom.value
            ? size.value.cpu_cores > 0 &&
              size.value.memory_mib > 0 &&
              size.value.disk_mib > 0 &&
              (lxc.value ||
                  ipv4Count.value + (Number(form.resources.ipv6_count) || 0) >
                      0) &&
              (form.placement === 'group'
                  ? form.placement_group !== null
                  : form.node !== null)
            : chosenPackage.value !== undefined,
        lxc.value ? form.lxc_template !== null : form.os_template !== null,
        form.network_model !== null,
        form.hostname.trim() !== '' || hostnameTemplate.value !== '',
        true,
    ]);

    // Why Next is disabled, said beside it (English keys).
    const missingForNext = computed(() => {
        if (complete.value[step.value]) {
            return null;
        }

        return (
            [
                'Choose a location.',
                custom.value
                    ? 'Enter CPU, memory, disk and at least one IP address, then choose where the server goes.'
                    : 'Choose a package.',
                lxc.value
                    ? 'Choose an LXC template.'
                    : 'Choose an operating system.',
                'Choose a network model.',
                'Enter a hostname.',
            ][step.value] ?? null
        );
    });

    // A new step takes focus on its (visually hidden) name, so screen readers
    // say where they are and Tab goes on to its first field.
    const stepHeading = ref<HTMLElement | null>(null);
    watch(step, () => nextTick(() => stepHeading.value?.focus()));

    const go = (target: number) => {
        if (target <= reached.value) {
            step.value = target;
        }
    };

    const next = () => {
        if (complete.value[step.value] && step.value < last) {
            step.value++;
            reached.value = Math.max(reached.value, step.value);
        }
    };

    const optionLabel = (options: Option[], value: string | null) =>
        options.find((option) => option.value === value)?.label ?? '—';

    const limit = (value: number | '', unit: string) =>
        value === '' ? trans('unlimited') : `${value} ${unit}`;

    // What the review step shows, as [label, value] rows.
    const summary = computed(() => {
        const placementLabel = !custom.value
            ? trans('Automatic (from the package)')
            : form.placement === 'group'
              ? trans('Placement group: :name', {
                    name: optionLabel(
                        props.placementGroups,
                        form.placement_group,
                    ),
                })
              : trans('Single node: :name', {
                    name: optionLabel(props.nodes, form.node),
                }) + (form.storage === '' ? '' : ` · ${form.storage}`);
        const r = resources.value;

        return [
            [trans('Location'), optionLabel(props.locations, form.location)],
            [trans('Placement'), placementLabel],
            [trans('Package'), chosenPackage.value?.label ?? trans('Custom')],
            [
                trans('Resources'),
                `${r.cpu_cores} vCPU · ${formatMib(Number(r.memory_mib))} · ${formatMib(Number(r.disk_gib) * 1024)}`,
            ],
            [
                trans('Network'),
                `${limit(r.port_speed_mbps, 'Mbps')} · ${limit(r.traffic_gb, 'GB')}`,
            ],
            [
                trans(lxc.value ? 'LXC template' : 'Operating system'),
                lxc.value
                    ? optionLabel(lxcTemplates.value, form.lxc_template)
                    : optionLabel(props.osTemplates, form.os_template),
            ],
            [
                trans('App'),
                form.app === ''
                    ? trans('No app')
                    : (props.apps.find((app) => app.slug === form.app)?.name ??
                      form.app),
            ],
            [
                trans('IP addresses'),
                `${r.ipv4_count}× IPv4, ${r.ipv6_count}× IPv6` +
                    (form.ipv4_addresses.length
                        ? ` · ${form.ipv4_addresses.join(', ')}`
                        : ''),
            ],
            [
                trans('Hostname'),
                form.hostname.trim() !== ''
                    ? form.hostname
                    : trans('From the location template: :template', {
                          template: hostnameTemplate.value,
                      }),
            ],
            [
                trans('Billing system'),
                testServer.value
                    ? trans('None (test server)')
                    : optionLabel(
                          billingSystemOptions.value,
                          form.billing_system,
                      ),
            ],
        ];
    });

    const submit = () => {
        if (form.processing) return;
        if (step.value !== last) {
            next();

            return;
        }

        const incomplete = complete.value.indexOf(false);
        if (incomplete >= 0) {
            step.value = incomplete;
            return;
        }
        if (missing.value) return;
        // A package brings its resources and placement; a custom server sends its own.
        form.transform(
            ({
                resources: entered,
                placement,
                placement_group,
                node,
                storage,
                ...data
            }) =>
                data.resource_mode === 'package'
                    ? data
                    : {
                          ...data,
                          ...entered,
                          package: null,
                          placement: lxc.value ? 'node' : placement,
                          placement_group,
                          node,
                          storage,
                          port_speed_mbps: optionalNumber(
                              entered.port_speed_mbps,
                          ),
                          traffic_gb: optionalNumber(entered.traffic_gb),
                          cpu_limit: optionalNumber(entered.cpu_limit),
                          cpu_units: optionalNumber(entered.cpu_units),
                          disk_mb_s: optionalNumber(entered.disk_mb_s),
                          disk_iops: optionalNumber(entered.disk_iops),
                          ...(lxc.value
                              ? {
                                    os_template: null,
                                    ipv6_count: 0,
                                    traffic_gb: null,
                                    cpu_limit: null,
                                    cpu_units: null,
                                    disk_mb_s: null,
                                    disk_iops: null,
                                    snapshot_slots: 0,
                                    backup_slots: 0,
                                }
                              : {}),
                      },
        ).submit(store(), {
            // Back to the first step with an error.
            onError: (problems) => {
                step.value = firstStepWithError(problems) ?? step.value;
            },
        });
    };
    return {
        form: fields(form, [
            'resource_mode',
            'location',
            'package',
            'placement',
            'placement_group',
            'node',
            'storage',
            'lxc_template',
            'resources',
            'os_template',
            'app',
            'app_inputs',
            'network_model',
            'ipv4_pool',
            'ipv4_addresses',
            'hostname',
            'root_password',
            'ssh_keys',
            'billing_system',
            'external_id',
            'external_client_id',
        ]),
        lxc,
        lxcTemplates,
        templatesLoading,
        templatesFailed,
        reloadTemplates,
        nodes,
        errors,
        step,
        reached,
        last,
        custom,
        modes,
        hostnameTemplate,
        generatedHostname,
        allowedOsTemplates,
        osIcon,
        modelOptions,
        size,
        ipv4Count,
        billingSystemOptions,
        testServer,
        missing,
        complete,
        missingForNext,
        stepHeading,
        go,
        summary,
        submit,
    };
}

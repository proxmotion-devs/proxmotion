import { destroy } from '@/routes/admin/packages';
import { fields } from '../infrastructure';
import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import type { BackupSchedule } from '@/lib/backupSchedules';
import { optionalNumber } from '@/lib/forms';
import type { OptionalNumber } from '@/lib/forms';
import { store, update } from '@/routes/admin/packages';
import { NETWORK_MODELS } from '@/types/admin';
import type { NetworkModel, Option, Package } from '@/types/admin';

export type Choice = { id: number; name: string; location: string };
export type TemplateChoice = { id: number; name: string; active: boolean };
export type Props = {
    packages: Package[];
    backupTargets?: { id: string; name: string }[];
    placementGroups: Choice[];
    /** Inactive templates are listed too: a package may name one to try it (docs/adr/0040). */
    osTemplates: TemplateChoice[];
    /** docs/adr/0035 §3 */
    firewallRulesets: Option[];
};

export function useIndex(props: Readonly<Props>) {
    const rulesetOptions = computed(() => [
        { value: '', label: trans('None: no rules, everything is allowed') },
        ...props.firewallRulesets,
    ]);

    // Placement groups grouped by location for the checkboxes.
    const byLocation = (choices: Choice[]) => {
        const groups = new Map<string, Choice[]>();

        for (const choice of choices) {
            groups.set(choice.location, [
                ...(groups.get(choice.location) ?? []),
                choice,
            ]);
        }

        return [...groups.entries()];
    };

    const groupsByLocation = computed(() => byLocation(props.placementGroups));

    const names = (choices: { id: number; name: string }[], ids: number[]) =>
        choices
            .filter((choice) => ids.includes(choice.id))
            .map((choice) => choice.name)
            .join(', ');

    const toggled = (
        ids: number[],
        id: number,
        value: boolean | 'indeterminate',
    ) =>
        value === true
            ? [...ids, id]
            : ids.filter((existing) => existing !== id);

    const toggleGroup = (id: number, value: boolean | 'indeterminate') => {
        form.placement_group_ids = toggled(form.placement_group_ids, id, value);
    };

    const toggleTemplate = (id: number, value: boolean | 'indeterminate') => {
        form.os_template_ids = toggled(form.os_template_ids, id, value);
    };

    const dialogOpen = ref(false);
    const editing = ref<Package | null>(null);

    const form = useForm({
        name: '',
        cpu_cores: 2,
        memory_mib: 4096,
        disk_gib: 40,
        traffic_gb: 2000 as OptionalNumber,
        port_speed_mbps: 1000 as OptionalNumber,
        over_quota_speed_mbps: '' as OptionalNumber,
        cpu_limit: '' as OptionalNumber,
        cpu_units: '' as OptionalNumber,
        disk_mb_s: '' as OptionalNumber,
        disk_iops: '' as OptionalNumber,
        reinstall_limit: '' as OptionalNumber,
        reinstall_period_days: 30 as OptionalNumber,
        ipv4_count: 1,
        ipv6_count: 1,
        snapshot_slots: 1,
        backup_slots: 1,
        backup_schedule: 'none' as BackupSchedule,
        backup_targets: [] as string[],
        network_models: ['bridged'] as NetworkModel[],
        is_active: true,
        sort_order: 0,
        placement_group_ids: [] as number[],
        os_template_ids: [] as number[],
        firewall_ruleset: '' as string | null,
    });

    const openForm = (pkg: Package | null) => {
        editing.value = pkg;
        form.clearErrors();
        form.defaults(
            pkg
                ? {
                      name: pkg.name,
                      cpu_cores: pkg.cpu_cores,
                      memory_mib: pkg.memory_mib,
                      disk_gib: Math.round(pkg.disk_mib / 1024),
                      traffic_gb:
                          pkg.traffic_bytes === null
                              ? ''
                              : Math.round(pkg.traffic_bytes / 1000 ** 3),
                      port_speed_mbps: pkg.port_speed_mbps ?? '',
                      over_quota_speed_mbps: pkg.over_quota_speed_mbps ?? '',
                      cpu_limit: pkg.cpu_limit ?? '',
                      cpu_units: pkg.cpu_units ?? '',
                      disk_mb_s: pkg.disk_mb_s ?? '',
                      disk_iops: pkg.disk_iops ?? '',
                      reinstall_limit: pkg.reinstall_limit ?? '',
                      reinstall_period_days: pkg.reinstall_period_days ?? 30,
                      ipv4_count: pkg.ipv4_count,
                      ipv6_count: pkg.ipv6_count,
                      snapshot_slots: pkg.snapshot_slots,
                      backup_slots: pkg.backup_slots,
                      backup_schedule: pkg.backup_schedule,
                      backup_targets: [...(pkg.backup_targets ?? [])],
                      network_models: [...pkg.network_models],
                      is_active: pkg.is_active,
                      sort_order: pkg.sort_order,
                      placement_group_ids: [...pkg.placement_group_ids],
                      os_template_ids: [...pkg.os_template_ids],
                      firewall_ruleset: pkg.firewall_ruleset ?? '',
                  }
                : {
                      name: '',
                      cpu_cores: 2,
                      memory_mib: 4096,
                      disk_gib: 40,
                      traffic_gb: 2000,
                      port_speed_mbps: 1000,
                      over_quota_speed_mbps: '',
                      cpu_limit: '',
                      cpu_units: '',
                      disk_mb_s: '',
                      disk_iops: '',
                      reinstall_limit: '',
                      reinstall_period_days: 30,
                      ipv4_count: 1,
                      ipv6_count: 1,
                      snapshot_slots: 1,
                      backup_slots: 1,
                      backup_schedule: 'none',
                      backup_targets: [],
                      network_models: ['bridged'],
                      is_active: true,
                      sort_order: 0,
                      placement_group_ids: [],
                      os_template_ids: [],
                      firewall_ruleset: '',
                  },
        );
        form.reset();
        dialogOpen.value = true;
    };

    const toggleModel = (
        model: NetworkModel,
        value: boolean | 'indeterminate',
    ) => {
        form.network_models =
            value === true
                ? [...form.network_models, model]
                : form.network_models.filter((existing) => existing !== model);
    };

    const networkModelErrors = computed(() =>
        Object.entries(form.errors)
            .filter(([key]) => key.startsWith('network_models'))
            .map(([, message]) => message)
            .join(' '),
    );

    const remove = (uuid: string, finish: () => void) =>
        router.visit(destroy(uuid), { preserveScroll: true, onFinish: finish });
    const submit = () => {
        if (form.processing) return;
        form.transform((data) => ({
            ...data,
            traffic_gb: optionalNumber(data.traffic_gb),
            port_speed_mbps: optionalNumber(data.port_speed_mbps),
            over_quota_speed_mbps: optionalNumber(data.over_quota_speed_mbps),
            cpu_limit: optionalNumber(data.cpu_limit),
            cpu_units: optionalNumber(data.cpu_units),
            disk_mb_s: optionalNumber(data.disk_mb_s),
            disk_iops: optionalNumber(data.disk_iops),
            reinstall_limit: optionalNumber(data.reinstall_limit),
            reinstall_period_days:
                data.reinstall_limit === ''
                    ? null
                    : optionalNumber(data.reinstall_period_days),
        })).submit(editing.value ? update(editing.value.uuid) : store(), {
            preserveScroll: true,
            onSuccess: () => (dialogOpen.value = false),
        });
    };

    const modelLabel = (value: string) =>
        NETWORK_MODELS.find((model) => model.value === value)?.label ?? value;
    return {
        rulesetOptions,
        groupsByLocation,
        names,
        toggleGroup,
        toggleTemplate,
        dialogOpen,
        editing,
        remove,
        form: fields(form, [
            'name',
            'cpu_cores',
            'memory_mib',
            'disk_gib',
            'traffic_gb',
            'port_speed_mbps',
            'over_quota_speed_mbps',
            'cpu_limit',
            'cpu_units',
            'disk_mb_s',
            'disk_iops',
            'reinstall_limit',
            'reinstall_period_days',
            'ipv4_count',
            'ipv6_count',
            'snapshot_slots',
            'backup_slots',
            'backup_schedule',
            'backup_targets',
            'network_models',
            'is_active',
            'sort_order',
            'placement_group_ids',
            'os_template_ids',
            'firewall_ruleset',
        ]),
        openForm,
        toggleModel,
        networkModelErrors,
        submit,
        modelLabel,
    };
}

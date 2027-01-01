import type { HealthProblem, NodeStatus, StorageHealth } from '@/types/admin';

/** The ranges of the dashboard's charts (App\Domain\Dashboard\Overview::RANGES). */
export type DashboardRange = 'hour' | 'day' | 'week';

/** One node as LiveMetrics read it last (docs/adr/0059 §1). Figures are null until read. */
export type LiveNode = {
    uuid: string;
    name: string;
    cluster: { uuid: string; name: string };
    status: NodeStatus;
    is_maintenance: boolean;
    /** Whether LiveMetrics has read this node at all. */
    read: boolean;
    error: string | null;
    /** In per cent. */
    cpu: number | null;
    iowait: number | null;
    /** I/O wait at or above its threshold for 5 minutes. */
    iowait_alert: boolean;
    /** Load average of the last minute. */
    load: number | null;
    cpus: number | null;
    /** The clock of one thread. */
    cpu_mhz: number | null;
    cpu_model: string | null;
    /** The clock of all threads, and the part of it in use. */
    cpu_total_mhz: number | null;
    cpu_used_mhz: number | null;
    memory_used: number | null;
    memory_total: number | null;
    /** Memory of its running guests. */
    memory_sold: number | null;
    memory_overcommit: number;
    vcpus_sold: number | null;
    ksm_bytes: number | null;
    /** Bytes per second. */
    net_in: number | null;
    net_out: number | null;
    /** Received and sent by its running guests, bytes per second; null before the second reading. */
    guest_net_in?: number | null;
    guest_net_out?: number | null;
    disk_read: number | null;
    disk_write: number | null;
    vms_running: number | null;
    vms_stopped: number | null;
};

export type LiveOverview = {
    /** The oldest collection of the clusters shown. */
    collected_at: string | null;
    errors: { cluster: string; error: string }[];
    nodes: LiveNode[];
    totals: {
        nodes: number;
        nodes_online: number;
        vms_running: number | null;
        vms_stopped: number | null;
        memory_used: number | null;
        memory_total: number | null;
        memory_sold: number | null;
        ksm_bytes: number | null;
        cpus: number | null;
        vcpus_sold: number | null;
        cpu_total_mhz: number | null;
        cpu_used_mhz: number | null;
        /** Bytes per second through all nodes' interfaces. */
        net_in: number | null;
        net_out: number | null;
        /** Bytes per second of all running guests. */
        guest_net_in?: number | null;
        guest_net_out?: number | null;
    };
};

/** One point of the charts: CPU, I/O wait and memory in per cent, rates per second. */
export type HistoryPoint = {
    /** Milliseconds. */
    time: number;
    cpu: number | null;
    iowait: number | null;
    memory: number | null;
    net_in: number | null;
    net_out: number | null;
    disk_read: number | null;
    disk_write: number | null;
};

/** A panel task or a Proxmox task of the nodes shown. */
export type RecentTask = {
    source: 'panel' | 'proxmox';
    id: string;
    /** The panel's task type, or Proxmox's (qmstart, vzdump…). */
    type: string;
    /** Proxmox's target, e.g. a VMID. */
    target: string | null;
    /** `terminated` is set for the panel's tasks of terminated servers. */
    server: { uuid: string; hostname: string; terminated?: boolean } | null;
    node: string | null;
    user: string | null;
    status: 'queued' | 'running' | 'succeeded' | 'failed';
    error: string | null;
    started_at: string | null;
    finished_at: string | null;
};

/** The recent tasks' filters and length (Overview::taskQuery). */
export type TasksQuery = {
    limit: number;
    source: 'panel' | 'proxmox' | null;
    status: 'running' | 'succeeded' | 'failed' | null;
};

/** A running guest's network traffic in bytes per second (Overview::traffic). */
export type GuestTraffic = {
    vmid: number;
    name: string | null;
    node: string;
    cluster: string;
    in: number;
    out: number;
    server: { uuid: string; hostname: string } | null;
};

export type TopItem = { uuid: string; name: string; count: number };

export type IpAddressUse = {
    total: number;
    used: number;
    reserved: number;
    percent: number | null;
    /** Where the bar turns amber and red. */
    warning: number;
    critical: number;
};

export type ServerCounts = Record<
    'total' | 'active' | 'suspended' | 'busy' | 'terminating' | 'error',
    number
>;

export type DashboardThresholds = {
    memory: number;
    iowait: number;
    temperature_warning: number;
    temperature_critical: number;
};

/** One thing an alert names: a node, a server, a storage… */
export type AlertSubject = {
    name: string;
    detail: string | null;
    href: string | null;
};

/** One alert of the header's bell (App\Domain\Dashboard\Attention, docs/adr/0059 §5). */
export type AlertItem = {
    key: string;
    level: 'critical' | 'warning';
    count: number;
    /** The IPv4 pool's use in per cent, for ip-pool. */
    value: number | null;
    href: string | null;
    /** The first five things it counts. */
    subjects: AlertSubject[];
    /** Ignored by this administrator until what it counts changes. */
    dismissed: boolean;
};

/** A storage of a node, as its page shows it (docs/adr/0059 §6). */
export type NodeStorage = {
    id: number;
    name: string;
    type: string;
    is_shared: boolean;
    is_available: boolean;
    total_bytes: number | null;
    used_bytes: number | null;
    health: StorageHealth;
    health_problems: HealthProblem[];
    metadata_used_bytes: number | null;
    metadata_total_bytes: number | null;
    /** The node page: the panel's servers whose disk it holds. */
    servers?: StorageServer[];
    /** The dashboard: the node of a local storage, null for a shared one. */
    node?: { uuid: string; name: string } | null;
    cluster?: string;
    /** The dashboard: how many of the panel's servers have their disk here. */
    server_count?: number;
    allocated_bytes?: number;
    /** Where it lives: lvm:<vg>, zfs:<pool>, mount:<device>, network. */
    disk_backing?: string | null;
    /** The node's physical disks it lives on. */
    disk_devpaths?: string[];
    /** Whether that is a guess (the root file system, a pool of files). */
    disk_guessed?: boolean;
    /** The dashboard: the storage on the same file system, whose space counts instead. */
    same_as?: string | null;
};

export type StorageServer = {
    uuid: string;
    hostname: string;
    status: string;
    disk_bytes: number;
};

export type StorageTotals = {
    storages: number;
    total_bytes: number;
    used_bytes: number;
    free_bytes: number;
    servers: number;
    allocated_bytes: number;
    disks: number;
    disk_bytes: number;
};

/** Overview::storage(): the space of the storages shown. */
export type StorageOverview = {
    totals: StorageTotals & {
        disk_health: StorageHealth;
        hottest_celsius: number | null;
    };
    nodes: {
        uuid: string;
        name: string;
        cluster: string;
        status: string;
        total_bytes: number;
        used_bytes: number;
        disks: number;
        disk_bytes: number;
    }[];
    storages: NodeStorage[];
};

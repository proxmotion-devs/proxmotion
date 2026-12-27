<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\BackupSchedule;
use App\Enums\GuestType;
use App\Enums\NetworkModel;
use App\Enums\NodeStatus;
use App\Enums\OsPlatform;
use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Enums\SuspendMode;
use App\Enums\SuspensionCause;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A customer VPS. The customer lives in the billing system; the server only
 * keeps its ids (billing system, external_id, external_client_id). Its resources are copied from the package (or entered as custom
 * resources) at creation time, so later package edits do not change existing servers.
 *
 * Nothing on this model is mass-assignable: servers are only created and
 * changed by the provisioning code (forceFill).
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $package_id
 * @property int $location_id
 * @property int $cluster_id
 * @property int $node_id
 * @property int|null $storage_id
 * @property int|null $os_template_id
 * @property int $vmid
 * @property GuestType $guest_type
 * @property string|null $lxc_archive
 * @property string|null $mac_address
 * @property array<int, array{bridge: string, vlan_tag: int|null, mac: string|null}>|null $network_cards
 * @property string $hostname
 * @property string|null $vm_name the Proxmox VM name of a server named from its template before 2026-10-20, its primary address (docs/adr/0031 §2a); see vmName()
 * @property ServerStatus $status
 * @property ServerOrigin $origin
 * @property bool $is_test drafts of apps may be tried on it (docs/adr/0018 §7); never has a billing system
 * @property NetworkModel $network_model
 * @property int $cpu_cores
 * @property int $memory_mib
 * @property int $disk_mib
 * @property int|null $port_speed_mbps
 * @property int|null $throttled_mbps the lower speed its cards have now, over its traffic quota (docs/adr/0087); null: not lowered
 * @property int|null $traffic_bytes
 * @property string|null $cpu_limit at most this many cores' worth of CPU time, e.g. "1.50" (docs/adr/0034); null: unlimited
 * @property int|null $cpu_units relative CPU weight on a busy node
 * @property int|null $disk_mb_s read and write throughput of the boot disk, MB/s each
 * @property int|null $disk_iops read and write operations per second of the boot disk, each
 * @property int $snapshot_slots how many snapshots it may have (docs/adr/0051); 0: none
 * @property int $backup_slots how many backups it may have; 0: none
 * @property BackupSchedule|null $backup_schedule its own backup schedule (docs/adr/0051 §6); null: its package's
 * @property string|null $backup_scheduled_month local month of the last monthly window (YYYY-MM)
 * @property Carbon|null $backup_scheduled_at when the schedule last queued a backup of it
 * @property bool $disk_resize_pending a rollback or restore grew the disk: the disk_resized script runs with the next guest refresh
 * @property bool $guest_refresh_pending rolled back while stopped: addresses, hostname and SSH keys go into the guest at its next start (docs/adr/0051 §5)
 * @property string|null $root_password
 * @property bool $root_password_unverified typed in by an administrator when the VM was adopted, never checked (docs/adr/0088)
 * @property OsPlatform|null $adopted_platform of an adopted VM without an OS template, from its OS type on Proxmox
 * @property bool $root_password_unrevealed the billing system has not fetched the current root password yet
 * @property bool $reboot_required changed CPU or memory waits for the VM's next restart
 * @property string|null $ssh_keys
 * @property string|null $suspension_reason
 * @property SuspensionCause|null $suspension_cause set when the panel suspended the server itself (docs/adr/0039)
 * @property SuspendMode|null $suspend_mode how a suspended server was suspended (docs/adr/0058)
 * @property int|null $billing_system_id the billing system that owns the server; only its API tokens see it
 * @property string|null $external_id billing service id, unique within the billing system
 * @property string|null $external_client_id billing customer id
 * @property Carbon|null $provisioned_at
 * @property array{checked_at: string, checks: list<array{key: string, status: string, params: array<string, string>, detail: string|null}>}|null $verification the latest checks from inside the server (ServerVerifier)
 * @property Carbon|null $firewall_checked_at when FirewallChecker last compared its VM firewall (docs/adr/0033)
 * @property string $firewall_policy what happens to incoming traffic no firewall rule matches: accept or drop (docs/adr/0035)
 * @property array{time: int, uptime: int|null, net_in: int|null, net_out: int|null, disk_read: int|null, disk_write: int|null}|null $usage_counters Proxmox's counters at the previous collection (UsageCollector)
 * @property list<string>|null $removed_card_macs MAC addresses of the cards the panel removed: a rollback or restore that brings one back removes it again (docs/adr/0076)
 * @property list<string|array<string, mixed>>|null $stale_volumes old disk copies a disk move left on a storage (plain volume ids from before 0.1.9-rc.3), deleted at the next restart through the panel (App\Provisioning\StaleVolumes)
 * @property bool $usage_exempt usage violations are recorded but never acted on (docs/adr/0039)
 * @property bool $reinstall_limit_custom reinstall_limit and reinstall_period_days apply instead of the package's (docs/adr/0045)
 * @property int|null $reinstall_limit the server's own limit of reinstalls by its billing system; null: unlimited
 * @property int|null $reinstall_period_days the rolling window of reinstall_limit, in days
 * @property Carbon|null $reinstalls_reset_at only reinstalls after it count towards the limit
 * @property Carbon|null $terminated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Package|null $package
 * @property-read BillingSystem|null $billingSystem
 * @property-read Location $location
 * @property-read Cluster $cluster
 * @property-read Node $node
 * @property-read Storage|null $storage
 * @property-read OsTemplate|null $osTemplate
 */
#[Hidden(['root_password'])]
class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory, HasPublicUuid;

    use RespectsAccessScope;

    /** @var array<string, mixed> */
    protected $attributes = [
        'guest_type' => GuestType::Qemu->value,
    ];

    protected static function booted(): void
    {
        static::saving(function (Server $server) {
            // Any password the panel sets itself replaces the one typed in at adoption.
            if ($server->isDirty('root_password') && ! $server->isDirty('root_password_unverified')) {
                $server->root_password_unverified = false;
            }
        });
    }

    /** Windows or not: of its OS template, else of the adopted VM; null when the panel does not know. */
    public function platform(): ?OsPlatform
    {
        return $this->osTemplate->platform ?? $this->adopted_platform;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'network_cards' => 'array',
            'removed_card_macs' => 'array',
            'guest_type' => GuestType::class,
            'vmid' => 'integer',
            'status' => ServerStatus::class,
            'origin' => ServerOrigin::class,
            'network_model' => NetworkModel::class,
            'cpu_cores' => 'integer',
            'memory_mib' => 'integer',
            'disk_mib' => 'integer',
            'port_speed_mbps' => 'integer',
            'throttled_mbps' => 'integer',
            'traffic_bytes' => 'integer',
            'cpu_limit' => 'decimal:2',
            'cpu_units' => 'integer',
            'disk_mb_s' => 'integer',
            'disk_iops' => 'integer',
            'snapshot_slots' => 'integer',
            'backup_slots' => 'integer',
            'backup_schedule' => BackupSchedule::class,
            'backup_scheduled_at' => 'datetime',
            'guest_refresh_pending' => 'boolean',
            'disk_resize_pending' => 'boolean',
            'root_password' => 'encrypted',
            'root_password_unrevealed' => 'boolean',
            'root_password_unverified' => 'boolean',
            'adopted_platform' => OsPlatform::class,
            'reboot_required' => 'boolean',
            'is_test' => 'boolean',
            'provisioned_at' => 'datetime',
            'verification' => 'array',
            'firewall_checked_at' => 'datetime',
            'suspension_cause' => SuspensionCause::class,
            'suspend_mode' => SuspendMode::class,
            'usage_counters' => 'array',
            'stale_volumes' => 'array',
            'usage_exempt' => 'boolean',
            'reinstall_limit_custom' => 'boolean',
            'reinstall_limit' => 'integer',
            'reinstall_period_days' => 'integer',
            'reinstalls_reset_at' => 'datetime',
            'terminated_at' => 'datetime',
        ];
    }

    /**
     * The speed its network cards get, in Mbps: its port speed, or the lower one
     * while it is over its traffic quota (docs/adr/0087); null for unlimited.
     */
    public function effectivePortSpeed(): ?int
    {
        $speeds = array_filter([$this->port_speed_mbps, $this->throttled_mbps], fn (?int $speed) => $speed !== null);

        return $speeds === [] ? null : min($speeds);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOccupying(Builder $query): void
    {
        $query->whereIn('status', ServerStatus::occupying());
    }

    /**
     * @return BelongsTo<BillingSystem, $this>
     */
    public function billingSystem(): BelongsTo
    {
        return $this->belongsTo(BillingSystem::class);
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function cluster(): BelongsTo
    {
        // Also one removed from the panel, which only terminated servers point at (docs/adr/0057).
        return $this->belongsTo(Cluster::class)->withTrashed();
    }

    /**
     * Whether its node or cluster was not usable at the last sync. Only then may an
     * administrator say it is gone for good and delete the server from the panel
     * alone (docs/adr/0057 §8).
     */
    public function onLostNode(): bool
    {
        return $this->node->status !== NodeStatus::Online
            || $this->cluster->last_sync_error !== null
            || ! $this->cluster->is_active;
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        // Also a node removed from the panel, which only terminated servers point at (docs/adr/0057).
        return $this->belongsTo(Node::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Storage, $this>
     */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(Storage::class);
    }

    /**
     * @return BelongsTo<OsTemplate, $this>
     */
    public function osTemplate(): BelongsTo
    {
        return $this->belongsTo(OsTemplate::class);
    }

    /**
     * @return HasMany<IpAddress, $this>
     */
    public function ipAddresses(): HasMany
    {
        // The primary address of each version first (docs/adr/0011); without one, the oldest.
        return $this->hasMany(IpAddress::class)->orderByDesc('is_primary')->orderBy('id');
    }

    /**
     * Whether its firewall drops incoming traffic no rule allows (docs/adr/0035).
     */
    public function blocksByDefault(): bool
    {
        return $this->firewall_policy === 'drop';
    }

    /**
     * The inbound rules of its firewall, in order (docs/adr/0035).
     *
     * @return HasMany<ServerFirewallRule, $this>
     */
    public function firewallRules(): HasMany
    {
        return $this->hasMany(ServerFirewallRule::class)->orderBy('position');
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * Its moves to other nodes, clusters and locations (docs/adr/0037), newest first.
     *
     * @return HasMany<ServerMove, $this>
     */
    public function moves(): HasMany
    {
        return $this->hasMany(ServerMove::class)->latest('id');
    }

    /**
     * @return HasMany<ServerDrift, $this>
     */
    public function drifts(): HasMany
    {
        return $this->hasMany(ServerDrift::class);
    }

    /**
     * @return HasMany<TrafficPeriod, $this>
     */
    public function trafficPeriods(): HasMany
    {
        return $this->hasMany(TrafficPeriod::class);
    }

    /**
     * @return HasMany<Backup, $this>
     */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }

    /**
     * @return HasMany<Snapshot, $this>
     */
    public function snapshots(): HasMany
    {
        return $this->hasMany(Snapshot::class);
    }

    /**
     * @return HasMany<UsageRollup, $this>
     */
    public function usageRollups(): HasMany
    {
        return $this->hasMany(UsageRollup::class);
    }

    /**
     * @return HasMany<UsageViolation, $this>
     */
    public function usageViolations(): HasMany
    {
        return $this->hasMany(UsageViolation::class);
    }

    /**
     * @return HasMany<AppInstallation, $this>
     */
    public function appInstallations(): HasMany
    {
        return $this->hasMany(AppInstallation::class);
    }

    /**
     * Rights to install paid apps (docs/adr/0019), revoked ones included.
     *
     * @return HasMany<AppEntitlement, $this>
     */
    public function appEntitlements(): HasMany
    {
        return $this->hasMany(AppEntitlement::class);
    }

    /**
     * The name of its Proxmox VM: the hostname, or the primary address of a
     * server named from its location's template before 2026-10-20 that has
     * not been reinstalled since (docs/adr/0031 §2a).
     */
    public function vmName(): string
    {
        return $this->vm_name ?? $this->hostname;
    }

    public function lxcOwnershipMarker(): string
    {
        return 'Proxmotion server '.$this->uuid;
    }

    public function matchesLxcDescription(string $description): bool
    {
        return explode("\n", str_replace("\r\n", "\n", trim($description)), 2)[0] === $this->lxcOwnershipMarker();
    }

    /**
     * Left in a status only a task should hold (creating, reinstalling,
     * deleting) with no task queued or running: its task ended without
     * updating the server. Treated like an error, so it can be retried.
     */
    public function isStranded(): bool
    {
        return in_array($this->status, [ServerStatus::Pending, ServerStatus::Provisioning, ServerStatus::Reinstalling, ServerStatus::Terminating], true)
            && ! $this->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->exists();
    }

    /**
     * @return HasOne<Task, $this>
     */
    public function latestTask(): HasOne
    {
        return $this->hasOne(Task::class)->latestOfMany();
    }

    /** @return HasOne<Task, $this> */
    public function latestCreationTask(): HasOne
    {
        return $this->hasOne(Task::class)->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('type', TaskType::Create));
    }

    /**
     * Its part of an administrator's resource scope (docs/adr/0067 §2.3).
     *
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('node_id'), $scope->nodes);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Apps\AppEligibility;
use App\Domain\Apps\AppNotEligible;
use App\Domain\Apps\AppNotEntitled;
use App\Domain\Apps\AppUpgrades;
use App\Domain\Apps\LiveAppPolls;
use App\Domain\Apps\OrderedAppOptions;
use App\Domain\Apps\RecipeAction;
use App\Domain\Apps\RecipeInput;
use App\Domain\Backups\BackupSchedules;
use App\Domain\Backups\ServerBackups;
use App\Domain\Backups\ServerSnapshots;
use App\Domain\Firewall\ServerFirewalls;
use App\Domain\Infrastructure\ContainerCatalog;
use App\Domain\Infrastructure\OsIcons;
use App\Domain\Notes\InternalNotes;
use App\Domain\Servers\EffectiveLimits;
use App\Domain\Servers\GuestAgentProbe;
use App\Domain\Servers\GuestObservation;
use App\Domain\Servers\HostnameChanger;
use App\Domain\Servers\ListedPowerStates;
use App\Domain\Servers\MoveOptions;
use App\Domain\Servers\PasswordGenerator;
use App\Domain\Servers\ReinstallLimits;
use App\Domain\Servers\ReinstallOptions;
use App\Domain\Servers\ResourceOptions;
use App\Domain\Servers\ServerLiveState;
use App\Domain\Servers\ServerPasswords;
use App\Domain\Servers\ServerPower;
use App\Domain\Servers\ServerReinstaller;
use App\Domain\Servers\ServerSearch;
use App\Domain\Servers\ServerSshKeys;
use App\Domain\Settings\PanelSettings;
use App\Domain\Usage\SuspensionTakeover;
use App\Domain\Usage\TrafficPeriods;
use App\Enums\AppInstallationStatus;
use App\Enums\AppRunKind;
use App\Enums\AppRunStatus;
use App\Enums\DriftType;
use App\Enums\GuestType;
use App\Enums\IpVersion;
use App\Enums\NetworkModel;
use App\Enums\NodeStatus;
use App\Enums\Permission;
use App\Enums\PowerAction;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AddressChangeRequest;
use App\Http\Requests\Admin\ChangeResourcesRequest;
use App\Http\Requests\Admin\DestroyServerRequest;
use App\Http\Requests\Admin\ReinstallContainerRequest;
use App\Http\Requests\Admin\ServerRequest;
use App\Http\Requests\Admin\SuspendServerRequest;
use App\Http\Requests\HostnameRequest;
use App\Http\Requests\RebuildRequest;
use App\Http\Requests\ReinstallRequest;
use App\Models\AppEntitlement;
use App\Models\AppInstallation;
use App\Models\AppLog;
use App\Models\AppRecipe;
use App\Models\AppRun;
use App\Models\AuditLog;
use App\Models\BackupTarget;
use App\Models\BillingSystem;
use App\Models\CustomScript;
use App\Models\FirewallRuleset;
use App\Models\GuestScriptLog;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\OsTemplate;
use App\Models\Package;
use App\Models\PlacementGroup;
use App\Models\Server;
use App\Models\ServerDrift;
use App\Models\Storage;
use App\Models\Task;
use App\Models\UsageViolation;
use App\Models\User;
use App\Provisioning\AddressChanger;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Exceptions\TaskAlreadyRunning;
use App\Provisioning\IpAllocator;
use App\Provisioning\Moves\DiskMover;
use App\Provisioning\Network\AddressPools;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\Placement\NodePlacer;
use App\Provisioning\ResourceChanger;
use App\Provisioning\ServerCreator;
use App\Provisioning\TaskEstimates;
use App\Provisioning\TaskFailer;
use App\Provisioning\TaskPlan;
use App\Provisioning\TaskRunner;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Support\ScalarInput;
use App\Support\Time\PanelTime;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ServerController extends Controller
{
    /**
     * Free addresses per pool offered on the create form; larger pools list the first ones.
     */
    private const CHOOSABLE_ADDRESSES = 1024;

    public function __construct(
        private readonly TaskRunner $tasks,
        private readonly ServerPower $power,
    ) {}

    public function index(Request $request, ListedPowerStates $powerStates, ServerSearch $finder): Response
    {
        $showTerminated = $request->boolean('terminated');
        // One status only, e.g. the suspended servers; unknown values list them all.
        $status = ServerStatus::tryFrom(ScalarInput::text($request, 'status'));
        // Part of a hostname, VM name, billing service or customer ID, IP address, or a VMID.
        $search = mb_substr(ScalarInput::text($request, 'search'), 0, 100);

        $servers = $finder->matching($search)
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($status === null && ! $showTerminated, fn ($query) => $query->occupying())
            // Terminated servers leave the list after the days of Panel settings; nothing is deleted.
            ->when(($listedDays = (int) PanelSettings::get('terminated_listed_days')) > 0, fn ($query) => $query->where(
                fn ($query) => $query->where('status', '!=', ServerStatus::Terminated)->orWhere('terminated_at', '>=', now()->subDays($listedDays))
            ))
            ->with(['node:id,name', 'location:id,name', 'package:id,name', 'billingSystem:id,name', 'ipAddresses:id,server_id,address'])
            ->withExists(['tasks as has_running_task' => fn ($query) => $query->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])])
            ->with(['drifts' => fn ($query) => $query->select(['id', 'server_id', 'type', 'actual'])->where('type', DriftType::FirewallMismatch)->whereNull('resolved_at')->whereNull('dismissed_at')])
            ->latest()
            ->paginate(50)
            ->withQueryString();
        // The page's servers, for their power states once the list is shown (a copy: through() maps in place).
        $listed = $servers->getCollection()->values();

        return Inertia::render('admin/servers/Index', [
            'servers' => $servers->through(fn (Server $server) => [
                'uuid' => $server->uuid,
                'hostname' => $server->hostname,
                // Shown as the title when the hostname was generated (docs/adr/0031).
                'vm_name' => $server->vm_name,
                'status' => $server->status,
                'can_terminate' => in_array($server->status, ServerStatus::terminatable(), true) && ! $server->getAttribute('has_running_task'),
                'vmid' => $server->vmid,
                'guest_type' => $server->guest_type,
                'billing_system' => $server->billingSystem?->name,
                'external_id' => $server->external_id,
                'external_client_id' => $server->external_client_id,
                'node' => $server->node->name,
                'location' => $server->location->name,
                'package' => $server->package?->name,
                'addresses' => $server->ipAddresses->pluck('address'),
                // Its VM firewall does not stop spoofing (docs/adr/0033).
                'unprotected' => $server->drifts->contains(fn (ServerDrift $drift) => $drift->hasFirewallProblem()),
                // A network card is not as the panel recorded it (docs/adr/0076).
                'card_drift' => $server->drifts->contains(fn (ServerDrift $drift) => $drift->hasCardProblem()),
            ]),
            // Asked from Proxmox after the list is shown: one request per cluster.
            'power' => Inertia::defer(fn () => $powerStates->read($listed)),
            'showTerminated' => $showTerminated,
            'status' => $status,
            'search' => $search,
        ]);
    }

    public function create(Request $request, OrderedAppOptions $orderedApps, NodePlacer $placer, IpAllocator $ips): Response
    {
        // Inactive templates last: administrators may try one on a server before offering it (docs/adr/0024 §8).
        $osTemplates = OsTemplate::query()->with('osVersion.operatingSystem')->orderByDesc('is_active')->orderBy('sort_order')->orderBy('name')->get();

        return Inertia::render('admin/servers/Create', [
            'billingSystems' => BillingSystem::options(),
            'locations' => Location::query()->inScope()->orderBy('name')->get(['uuid', 'name', 'code', 'hostname_template'])
                // With a template, the hostname may stay empty (docs/adr/0031).
                ->map(fn (Location $location) => ['value' => $location->uuid, 'label' => $location->name, 'code' => $location->code, 'hostname_template' => $location->hostname_template]),
            'packages' => Package::query()->where('is_active', true)->with(['placementGroups:id,uuid', 'osTemplates:id,uuid'])->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (Package $package) => [
                    'value' => $package->uuid,
                    'label' => $package->name,
                    'network_models' => $package->network_models,
                    // Its values fill the resource fields, which stay editable.
                    ...ResourceOptions::packageValues($package),
                    // The placement groups its servers may be placed on; empty for any.
                    'placement_groups' => $package->placementGroups->pluck('uuid')->values(),
                    // The OS templates its servers may use; empty for any (docs/adr/0040).
                    'os_templates' => $package->osTemplates->pluck('uuid')->values(),
                ]),
            // Active IPv4 pools with their free addresses, for choosing the addresses by hand.
            'ipv4Pools' => function () use ($ips) {
                $pools = IpPool::query()->inScope()
                    ->where('is_active', true)
                    ->where('version', IpVersion::V4)
                    ->with('location:id,uuid')
                    ->orderBy('name')
                    ->get();
                $summaries = $ips->freeIpv4Summaries($pools, self::CHOOSABLE_ADDRESSES);

                return $pools->map(fn (IpPool $pool) => [
                    'value' => $pool->uuid,
                    'label' => "{$pool->name} ({$pool->network})",
                    'bridge' => $pool->bridge,
                    'vlan_tag' => $pool->vlan_tag,
                    'location' => $pool->location->uuid,
                    'network_model' => $pool->network_model,
                    'free' => $summaries[$pool->id]['free'] ?? 0,
                    'addresses' => $summaries[$pool->id]['addresses'] ?? [],
                ]);
            },
            'placementGroups' => PlacementGroup::query()->inScope()->with(['location:id,uuid', 'storages:id,name,node_id', 'storages.node' => fn ($node) => $node->withoutTrashed()->select(['id', 'uuid'])])->orderBy('name')->get()
                ->map(fn (PlacementGroup $group) => [
                    'value' => $group->uuid,
                    'label' => $group->name,
                    'location' => $group->location->uuid,
                    // "<node uuid>/<storage name>" of the storages it lists; empty: those marked "use for servers".
                    // A removed node (soft-deleted) does not load: its storages are left out.
                    'storages' => $group->storages->filter(fn (Storage $storage) => $storage->getRelation('node') !== null)->map(fn (Storage $storage) => "{$storage->node->uuid}/{$storage->name}")->values(),
                ]),
            'osTemplates' => $osTemplates->map(fn (OsTemplate $template) => [
                'value' => $template->uuid,
                'label' => $template->is_active ? $template->name : $template->name.' ('.__('inactive').')',
                'icon' => OsIcons::forTemplate($template),
                // An inactive one makes a test server without a billing system (docs/adr/0024 §8).
                'active' => $template->is_active,
            ]),
            // ?os_template= from an OS template's check (no running server yet).
            'selectedOsTemplate' => $osTemplates->firstWhere('uuid', $request->query('os_template'))?->uuid,
            // Apps that can come with the server (docs/adr/0016 §5).
            'apps' => fn () => $orderedApps->for($osTemplates),
            // Nodes of active clusters with the storages that take VM disks, for choosing the placement by hand;
            // not those Proxmox no longer reports (docs/adr/0057).
            'nodes' => function () use ($placer) {
                $nodes = Node::query()->inScope()
                    ->whereHas('cluster', fn ($query) => $query->where('is_active', true))
                    ->where('status', '!=', NodeStatus::Unknown)
                    ->with(['cluster.location:id,uuid', 'placementGroups:id,uuid', 'storages' => fn ($query) => $query->where('is_available', true)->orderBy('name')])
                    ->orderBy('name')
                    ->get();
                $capacities = $placer->preloadNodeCapacities($nodes);
                $freeDisk = $placer->preloadStorageFreeMib($nodes);

                return $nodes->map(fn (Node $node) => [
                    'value' => $node->uuid,
                    'label' => "{$node->name} ({$node->cluster->name})",
                    'location' => $node->cluster->location->uuid,
                    'cluster' => $node->cluster->uuid,
                    'placement_groups' => $node->placementGroups->pluck('uuid')->values(),
                    'online' => $node->status === NodeStatus::Online,
                    'maintenance' => $node->is_maintenance,
                    'lxc_enabled' => $node->lxc_provisioning_enabled,
                    // What is left after over-commit, to warn before a server does not fit.
                    'capacity' => $capacities[$node->id] ?? ['cpu_cores' => null, 'memory_mib' => null, 'servers' => null],
                    'storages' => $node->storages
                        ->filter(fn (Storage $storage) => ($storage->supportsVmDisks() || in_array('rootdir', $storage->content, true)) && $storage->total_bytes !== null)
                        ->map(fn (Storage $storage) => [
                            'name' => $storage->name,
                            'type' => $storage->type,
                            'content' => $storage->content,
                            'shared' => $storage->is_shared,
                            'use_for_servers' => $storage->use_for_servers,
                            'free_mib' => max(0, (int) ($freeDisk[$storage->id] ?? 0)),
                        ])
                        ->values(),
                ]);
            },
        ]);
    }

    public function store(ServerRequest $request, ServerCreator $creator, #[CurrentUser] User $admin): RedirectResponse
    {
        try {
            $server = $creator->create($request->toNewServer(), $admin);
        } catch (AppNotEligible $e) {
            throw ValidationException::withMessages(['app' => $e->translatedMessage()]);
        } catch (ProvisioningException $e) {
            throw ValidationException::withMessages(['server' => $e->translatedMessage()]);
        } catch (ProxmoxException $e) {
            throw ValidationException::withMessages(['server' => __('Could not connect to Proxmox: :error', ['error' => $e->getMessage()])]);
        }

        $this->toast('success', 'Server :hostname is being created.', ['hostname' => $server->hostname]);

        return to_route('admin.servers.show', $server);
    }

    public function show(Request $request, Server $server, MoveOptions $moves, GuestAgentProbe $agent, ServerLiveState $state, AppEligibility $eligibility, AppUpgrades $upgrades, TaskFailer $failer, LiveAppPolls $live, IpAllocator $ips, TaskPlan $plan, TaskEstimates $estimates): Response|SymfonyResponse
    {
        if ($server->guest_type === GuestType::Lxc) {
            return $this->showContainer($server, $state, $failer, $plan, $estimates);
        }

        $server->load(['node:id,uuid,name', 'cluster:id,uuid,name,firewall_enabled,firewall_ebtables', 'location:id,uuid,name', 'package:id,name,reinstall_limit,reinstall_period_days,backup_schedule', 'billingSystem:id,name', 'osTemplate:id,operating_system_version_id,name,distribution,version,family,platform,icon_source,icon_value', 'osTemplate.osVersion.operatingSystem', 'storage:id,node_id,name,type,is_shared,disk_backing,disk_devpaths,disk_guessed', 'ipAddresses.pool:id,uuid,name,version,network_model,bridge,vlan_tag']);

        // The page's refreshes while an app script runs ask the guest, so step and progress show live (docs/adr/0021).
        if (in_array('apps', explode(',', (string) $request->header('X-Inertia-Partial-Data')), true)) {
            $live->server($server);
        }

        // Asked once per request for the deferred props below: the agent is pinged
        // only while the VM runs, so a VM stopped, deleted or moved in Proxmox is
        // not shown as a guest agent problem.
        $read = null;
        $liveState = function () use ($server, $state, &$read): array {
            return $read ??= $server->status === ServerStatus::Active
                ? $state->read($server)
                : ['power' => null, 'vm' => ServerLiveState::PRESENT, 'node' => null];
        };

        // The active apps, each with why it does not fit the server (null when it
        // fits), checked once for the three app props below.
        $checked = null;
        /** @return Collection<int, array{app: AppRecipe, problem: AppNotEligible|null}> */
        $appFits = function () use ($server, $eligibility, &$checked): Collection {
            return $checked ??= AppRecipe::query()->with(['latestVersion', 'osVersions'])->where('is_active', true)->orderBy('name')->get()
                ->map(fn (AppRecipe $app) => ['app' => $app, 'problem' => $eligibility->forServer($app, $server)]);
        };

        $cardNetworks = array_map(fn (array $card) => $card['bridge'].'|'.($card['vlan_tag'] ?? ''), (new NetworkCards)->cards($server));

        $page = Inertia::render('admin/servers/Show', [
            'server' => [
                'uuid' => $server->uuid,
                'hostname' => $server->hostname,
                // Shown as the title when the hostname was generated (docs/adr/0031).
                'vm_name' => $server->vm_name,
                'status' => $server->status,
                // In error, or stuck in a busy status after its task ended (Server::isStranded()).
                'can_retry' => $server->status === ServerStatus::Error || $server->isStranded(),
                // A failed creation may also be started over without its half-built VM (docs/adr/0032 §7).
                'can_rebuild' => $request->user()?->can('rebuild', $server) ?? false,
                // Then it may be deleted from the panel alone (docs/adr/0057 §8).
                'node_lost' => $server->onLostNode(),
                'origin' => $server->origin,
                'vmid' => $server->vmid,
                'network_model' => $server->network_model,
                'cpu_cores' => $server->cpu_cores,
                'memory_mib' => $server->memory_mib,
                'disk_mib' => $server->disk_mib,
                'port_speed_mbps' => $server->port_speed_mbps,
                // Lowered over its traffic quota (docs/adr/0087).
                'throttled_mbps' => $server->throttled_mbps,
                'traffic_bytes' => $server->traffic_bytes,
                'has_password' => $server->root_password !== null,
                // Typed in when the VM was adopted, never checked (docs/adr/0088).
                'password_unverified' => $server->root_password !== null && $server->root_password_unverified,
                'busy' => $server->status->isBusy(),
                'reboot_required' => $server->reboot_required,
                // Drafts of apps may be tried on it (docs/adr/0018 §7).
                'is_test' => $server->is_test,
                // Why it is suspended, and whether the panel did it itself (docs/adr/0039).
                'suspension_reason' => $server->suspension_reason,
                'suspension_cause' => $server->suspension_cause,
                // A suspension pauses it instead of shutting it down (docs/adr/0058); containers are always shut down.
                'suspends_paused' => $server->guest_type !== GuestType::Lxc && PanelSettings::get('suspend_mode') === 'pause',
                'usage_exempt' => $server->usage_exempt,
                'billing_system' => $server->billingSystem?->name,
                'external_id' => $server->external_id,
                'external_client_id' => $server->external_client_id,
                'cluster' => ['uuid' => $server->cluster->uuid, 'name' => $server->cluster->name],
                'firewall_note' => ($problem = $server->cluster->guestFirewallProblem()) === null ? null : __($problem),
                'node' => $server->node->name,
                'storage' => $server->storage?->name,
                'storage_disks' => $this->storageDisks($server),
                'location' => $server->location->name,
                'package' => $server->package?->name,
                'os_template' => $server->lxc_archive === null ? $server->osTemplate?->name : basename($server->lxc_archive),
                'os_icon' => $server->lxc_archive === null && $server->osTemplate !== null ? OsIcons::forTemplate($server->osTemplate) : null,
                'platform' => $server->platform()->value ?? 'linux',
                'addresses' => $server->ipAddresses->map(fn (IpAddress $address) => [
                    'address' => $address->address,
                    'version' => $address->pool->version,
                    'primary' => $server->ipAddresses->first(fn (IpAddress $other) => $other->pool->version === $address->pool->version)?->is($address) ?? false,
                    'pool' => ['uuid' => $address->pool->uuid, 'name' => $address->pool->name],
                    'card' => array_search(NetworkCards::key($address->pool), $cardNetworks, true),
                    'ptr' => $address->ptr,
                    'rdns_available' => $address->pool->network_model !== NetworkModel::Nat,
                    'ptr_pending' => $address->ptr !== null && $address->ptr_synced_at === null,
                ]),
                'provisioned_at' => $server->provisioned_at?->toIso8601String(),
                // The latest checks from inside the server (docs/adr/0032 §6).
                'verification' => $server->verification,
                // When its VM firewall was last found as anti-spoofing needs it, or compared (docs/adr/0033).
                'firewall_checked_at' => $server->firewall_checked_at?->toIso8601String(),
                'created_at' => $server->created_at?->toIso8601String(),
            ],
            'tasks' => fn () => $this->recentTasks($server, $failer, $plan, $estimates),
            // Staff notes (docs/adr/0091), never part of the billing API.
            'notes' => fn () => InternalNotes::describe($server),
            // Every limit with its package's value (docs/adr/0090).
            'limits' => fn () => EffectiveLimits::describe($server),
            // What the guest agent reports from inside, asked on its own as it may take long (docs/adr/0089).
            'observed' => Inertia::defer(fn () => $liveState()['power'] === 'running' ? app(GuestObservation::class)->read($server) : null, 'observed'),
            // Outputs of one installed app, after Show details (AppController::outputs()).
            // Asked from Proxmox after the page has loaded, so a slow cluster does not block it.
            'power' => Inertia::defer(fn () => $liveState()['power']),
            // Whether the VM is where the panel recorded it (ServerLiveState).
            'vm' => Inertia::defer(fn () => ['state' => $liveState()['vm'], 'node' => $liveState()['node']]),
            'reinstallOptions' => fn () => ReinstallOptions::for($server),
            // How often its billing system may reinstall it (docs/adr/0045).
            'reinstallLimit' => fn () => [
                ...app(ReinstallLimits::class)->usage($server),
                'server_limit' => $server->reinstall_limit,
                'server_period_days' => $server->reinstall_period_days,
                'package_limit' => $server->package?->reinstall_limit,
                'package_period_days' => $server->package?->reinstall_period_days,
                'has_package' => $server->package !== null,
                'reset_at' => $server->reinstalls_reset_at?->toIso8601String(),
            ],
            'resourceOptions' => fn () => ResourceOptions::for($server),
            // Moving the server (docs/adr/0037).
            'moveOptions' => fn () => $moves->for($server),
            // Moving its disk to another storage of its node (DiskMover).
            'diskMove' => fn () => [
                'storage' => $server->storage?->name,
                'unavailable' => DiskMover::unavailable($server)?->translatedMessage(),
                'targets' => DiskMover::targets($server)->map(fn (Storage $storage) => [
                    'id' => $storage->id,
                    'name' => $storage->name,
                    'type' => $storage->type,
                    'free_bytes' => $storage->freeBytes(),
                    // On retry the boot disk already fits. DiskMover checks the remaining disks on submission.
                    'fits' => $storage->id === $server->storage_id || $storage->freeBytes() === null || $storage->freeBytes() >= $server->disk_mib * 1024 * 1024,
                ])->values(),
            ],
            // The server's firewall and the rule sets that can be applied (docs/adr/0035).
            'firewall' => fn () => [
                ...app(ServerFirewalls::class)->describe($server),
                'rulesets' => FirewallRuleset::query()->where('is_active', true)->orderBy('name')->get(['uuid', 'name'])
                    ->map(fn (FirewallRuleset $ruleset) => ['value' => $ruleset->uuid, 'label' => $ruleset->name]),
            ],
            // The keys the panel manages on the server (docs/adr/0049).
            'sshKeys' => fn () => ['keys' => ServerSshKeys::describe($server), 'max' => ServerSshKeys::max()],
            // Snapshots of the VM (docs/adr/0051).
            'snapshots' => fn () => [
                'items' => ServerSnapshots::describe($server, withBlocked: true),
                'slots' => $server->snapshot_slots,
                'unavailable' => ServerSnapshots::unavailable($server)?->translatedMessage(),
            ],
            // Backups of the VM (docs/adr/0051 §4), with where they are.
            'backups' => function () use ($server) {
                $storage = ServerBackups::storageFor($server);

                return [
                    'items' => ServerBackups::describe($server, withStorage: true),
                    'can_download' => request()->user()?->hasPermission(Permission::ServersBackupsDownload),
                    'targets' => request()->user()?->hasPermission(Permission::ServersBackupsExport) ? BackupTarget::available()->get()->map->label() : [],
                    'slots' => $server->backup_slots,
                    'replaces' => $storage === null ? null : ServerBackups::replaces($server),
                    'unavailable' => ServerBackups::unavailable($server, $storage)?->translatedMessage(),
                    'storage' => $storage?->name,
                    // Scheduled backups (docs/adr/0051 §6).
                    'schedule' => [
                        'own' => $server->backup_schedule,
                        'package' => $server->package?->backup_schedule,
                        'effective' => BackupSchedules::of($server),
                        'timezone' => PanelTime::zone(),
                        'next_at' => BackupSchedules::nextAt($server, now())?->toIso8601String(),
                        'blocked' => BackupSchedules::blocked($server)?->translatedMessage(),
                    ],
                ];
            },
            // The location's pools: those addresses may be added from, and why not from the others (docs/adr/0028, 0097).
            'addressPools' => fn () => $this->addressPools($server, $ips, $cardNetworks)['usable'],
            'refusedPools' => fn () => $this->addressPools($server, $ips, $cardNetworks)['refused'],
            // Traffic of the current period and the latest violations (docs/adr/0039).
            'usage' => fn () => [
                'traffic' => TrafficPeriods::usage($server),
                'violations' => $server->usageViolations()->latest('id')->limit(10)->get()
                    ->map(fn (UsageViolation $violation) => [...$violation->toPayload(), 'label' => $violation->kind->label()]),
            ],
            // The template's published manual scripts and the latest custom script runs here (docs/adr/0043).
            'scripts' => fn () => $server->osTemplate === null ? [] : $server->osTemplate->customScripts()
                ->where('manual', true)
                ->whereNotNull('content')
                ->get(['uuid', 'name'])
                ->map(fn (CustomScript $script) => ['uuid' => $script->uuid, 'name' => $script->name]),
            'scriptRuns' => fn () => GuestScriptLog::query()->inScope()
                ->where('server_id', $server->id)
                ->whereNotNull('script_name')
                ->with(['server:id,uuid,hostname', 'task:id,status,type,input'])
                ->latest('id')
                ->limit(5)
                ->get()
                ->map(GuestScriptController::summary(...)),
            'drifts' => fn () => $server->drifts()->visible()->with(['cluster:id,uuid,name', 'server:id,uuid,hostname,status'])->get()
                ->map(fn (ServerDrift $drift) => DriftController::present($drift)),
            // Null (not asked) unless Proxmox says the VM runs.
            'agent' => Inertia::defer(fn () => $liveState()['power'] === 'running' ? $agent->reachable($server) : null),
            'apps' => fn () => $server->appInstallations()
                ->with([
                    'recipe:id,slug,name,is_active,latest_version_id', 'recipe.latestVersion', 'recipe.osVersions:id', 'version',
                    'runs' => fn ($query) => $query->with(['targetVersion', 'log:id,uuid,app_run_id'])->latest('id')->limit(50),
                    // Without their content: the dialog fetches it (docs/adr/0021).
                    'logs' => fn ($query) => $query->select(['id', 'uuid', 'app_installation_id', 'attempt', 'created_at'])->latest('id'),
                ])
                ->latest('id')
                ->get()
                ->map(function (AppInstallation $installation) use ($server, $upgrades) {
                    $installation->setRelation('server', $server);
                    $recipe = $installation->version->recipe();

                    return [
                        'uuid' => $installation->uuid,
                        'app' => $installation->recipe->name,
                        'version' => $installation->version->version,
                        'is_trial' => $installation->is_trial,
                        'status' => $installation->status,
                        'progress' => $installation->progress,
                        'step' => $installation->step,
                        'error' => $installation->error,
                        'created_at' => $installation->created_at?->toIso8601String(),
                        'finished_at' => $installation->finished_at?->toIso8601String(),
                        // What the app reported (panel address, passwords, client files), revealed with Show details.
                        'has_outputs' => (in_array($installation->status, [AppInstallationStatus::Installed, AppInstallationStatus::UpgradeFailed], true) && ($installation->outputs ?? []) !== [])
                            || $installation->runs->contains(fn (AppRun $run) => $run->kind === AppRunKind::Action && $run->status === AppRunStatus::Succeeded && ($run->outputs ?? []) !== []),
                        // docs/adr/0016 §4: uninstall and actions, and the latest runs.
                        'can_uninstall' => $recipe->canUninstall() && $installation->status->canUninstall(),
                        'actions' => $installation->status === AppInstallationStatus::Installed
                            ? array_map(fn (RecipeAction $action) => ['key' => $action->key, 'label' => $action->label, 'inputs' => array_map(fn (RecipeInput $input) => $input->toArray(), $action->inputs)], $recipe->actions)
                            : [],
                        'upgrade' => $upgrades->offer($installation),
                        'logs' => $installation->logs->map(fn (AppLog $log) => [
                            'uuid' => $log->uuid,
                            'attempt' => $log->attempt,
                            'created_at' => $log->created_at?->toIso8601String(),
                        ])->values(),
                        'runs' => $installation->runs->take(5)->map(fn (AppRun $run) => [
                            'uuid' => $run->uuid,
                            'kind' => $run->kind,
                            'target_version' => $run->targetVersion?->version,
                            'action' => $run->action === null ? null : ($recipe->action($run->action)->label ?? ['en' => $run->action]),
                            'status' => $run->status,
                            'step' => $run->step,
                            'error' => $run->error,
                            'log' => $run->log?->uuid,
                            'created_at' => $run->created_at?->toIso8601String(),
                        ])->values(),
                    ];
                }),
            // Rights to paid apps (docs/adr/0019), and the paid apps that fit the server and could be granted.
            'entitlements' => fn () => $server->appEntitlements()->with('recipe:id,slug,name')->latest('id')->limit(20)->get()
                ->map(fn (AppEntitlement $entitlement) => [
                    'uuid' => $entitlement->uuid,
                    'app' => $entitlement->recipe->name,
                    'source' => $entitlement->source,
                    'reference' => $entitlement->reference,
                    'active' => $entitlement->revoked_at === null,
                    'created_at' => $entitlement->created_at?->toIso8601String(),
                    'revoked_at' => $entitlement->revoked_at?->toIso8601String(),
                ]),
            'entitlementOptions' => fn () => $appFits()
                ->filter(fn (array $fit) => $fit['problem'] instanceof AppNotEntitled)
                ->map(fn (array $fit) => ['value' => $fit['app']->slug, 'label' => $fit['app']->name])
                ->values(),
            'appOptions' => fn () => $appFits()
                ->filter(fn (array $fit) => $fit['problem'] === null)
                ->map(fn (array $fit) => [
                    'slug' => $fit['app']->slug,
                    'name' => $fit['app']->name,
                    'inputs' => array_map(fn (RecipeInput $input) => $input->toArray(), $fit['app']->recipe()->inputs),
                ])
                ->values(),
            // Active apps that do not fit, with the first reason (only administrators see these;
            // billing systems get the eligible apps only).
            'unavailableApps' => fn () => $appFits()
                ->filter(fn (array $fit) => $fit['problem'] !== null)
                ->map(fn (array $fit) => ['slug' => $fit['app']->slug, 'name' => $fit['app']->name, 'reason' => $fit['problem']->translatedMessage()])
                ->values(),
        ]);

        // Outputs revealed once go as flash data, which Inertia never writes into
        // the browser's history, so they stay out of it on HTTP as well as HTTPS.
        $revealed = session('revealed_app_outputs');
        if (is_array($revealed)) {
            $page->flash('revealedAppOutputs', $revealed);
        }

        return $this->secretPage($page, is_array($revealed));
    }

    /**
     * The physical disks of the node the server's storage lives on
     * (StorageDisks, read with the storage health): null when the panel
     * does not know it.
     *
     * @return array{backing: string|null, guessed: bool, disks: list<array{devpath: string, model: string|null, type: string|null, size_bytes: int|null, health: string}>}|null
     */
    private function storageDisks(Server $server): ?array
    {
        $storage = $server->storage;

        if ($storage === null || $storage->disk_backing === null) {
            return null;
        }

        $devpaths = $storage->disk_devpaths ?? [];
        $found = NodeDisk::query()->where('node_id', $storage->node_id)->whereIn('devpath', $devpaths)->get()->keyBy('devpath');
        $disks = [];

        foreach ($devpaths as $devpath) {
            $disk = $found->get($devpath);

            if ($disk instanceof NodeDisk) {
                $disks[] = [
                    'devpath' => $disk->devpath,
                    'model' => $disk->model,
                    'type' => $disk->type,
                    'size_bytes' => $disk->size_bytes,
                    'health' => $disk->health->value,
                ];
            }
        }

        return ['backing' => $storage->disk_backing, 'guessed' => (bool) $storage->disk_guessed, 'disks' => $disks];
    }

    private function showContainer(Server $server, ServerLiveState $state, TaskFailer $failer, TaskPlan $plan, TaskEstimates $estimates): Response
    {
        $server->load(['node:id,name', 'cluster:id,name', 'location:id,name', 'storage:id,name', 'ipAddresses']);

        return Inertia::render('admin/servers/ShowContainer', [
            'server' => [
                'uuid' => $server->uuid,
                'hostname' => $server->hostname,
                'vmid' => $server->vmid,
                'status' => $server->status,
                'busy' => $server->status->isBusy(),
                'can_retry' => $server->status === ServerStatus::Error || $server->isStranded(),
                'has_password' => $server->root_password !== null,
                'can_terminate' => in_array($server->status, ServerStatus::terminatable(), true),
                'node_lost' => $server->onLostNode(),
                'archive' => $server->lxc_archive,
                'billing_system' => $server->billingSystem?->name,
                'cluster' => $server->cluster->name,
                'node' => $server->node->name,
                'location' => $server->location->name,
                'storage' => $server->storage?->name,
                'cpu_cores' => $server->cpu_cores,
                'memory_mib' => $server->memory_mib,
                'disk_mib' => $server->disk_mib,
                'addresses' => $server->ipAddresses->pluck('address')->values(),
            ],
            'tasks' => fn () => $this->recentTasks($server, $failer, $plan, $estimates),
            'notes' => fn () => InternalNotes::describe($server),
            'containerTemplates' => fn () => app(ContainerCatalog::class)->options($server->node()->firstOrFail()),
            'live' => Inertia::defer(fn () => $server->status === ServerStatus::Active
                ? $state->read($server)
                : ['power' => null, 'vm' => ServerLiveState::PRESENT, 'node' => null]),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function recentTasks(Server $server, TaskFailer $failer, TaskPlan $plan, TaskEstimates $estimates): array
    {
        return $server->tasks()->with('move')->latest('id')->limit(25)->get()->map(function (Task $task) use ($server, $failer, $plan, $estimates) {
            $task->setRelation('server', $server);
            $planned = $task->status === TaskStatus::Succeeded ? [] : $plan->steps($task);

            return [
                'uuid' => $task->uuid,
                'type' => $task->type,
                'status' => $task->status,
                'steps' => $task->steps,
                'planned_steps' => $planned,
                'estimate' => $estimates->remaining($task, $planned),
                'error' => $task->error,
                // Names and values of its time (docs/adr/0092); null for tasks before 1.0.9.
                'details' => $task->details === null ? null : Arr::except($task->details, 'before'),
                'created_at' => $task->created_at?->toIso8601String(),
                'started_at' => $task->started_at?->toIso8601String(),
                'finished_at' => $task->finished_at?->toIso8601String(),
                'can_fail' => $failer->canAbandon($task),
                'can_cancel' => $failer->canCancel($task),
            ];
        })->all();
    }

    public function suspend(SuspendServerRequest $request, Server $server, #[CurrentUser] User $admin, SuspensionTakeover $takeover): RedirectResponse
    {
        $reason = $request->reason();

        // Suspended by the panel over its traffic quota or a usage limit: the suspension becomes
        // the administrator's, so the panel never unsuspends it by itself (docs/adr/0039 §8).
        try {
            $takenOver = $takeover->takeOver($server, $reason);
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements());

            return back();
        }

        if ($takenOver) {
            AuditLog::record('server.suspended', $admin, $server, ['hostname' => $server->hostname, 'reason' => $reason, 'taken_over' => true], $request->ip());
            $this->toast('success', 'The server stays suspended until you or the billing system unsuspend it.');

            return back();
        }

        return $this->startTask($server, TaskType::Suspend, $admin, [ServerStatus::Active], 'Suspending the server…', function () use ($server, $admin, $request, $reason): void {
            AuditLog::record('server.suspended', $admin, $server, ['hostname' => $server->hostname, 'reason' => $reason], $request->ip());
        }, guard: function (Server $current) use ($reason): void {
            // Shown on the server page; cleared again when the server is unsuspended. Written
            // under the server's lock with the task, so a suspension that fails at once never
            // leaves it on an active server.
            $current->forceFill(['suspension_reason' => $reason])->save();
        });
    }

    public function unsuspend(Request $request, Server $server, #[CurrentUser] User $admin): RedirectResponse
    {
        return $this->startTask($server, TaskType::Unsuspend, $admin, [ServerStatus::Suspended], 'Starting the server…', function () use ($server, $admin, $request): void {
            AuditLog::record('server.unsuspended', $admin, $server, ['hostname' => $server->hostname], $request->ip());
        });
    }

    /**
     * Run the create pipeline again after a failure; it continues where it stopped.
     */
    public function power(Request $request, Server $server, PowerAction $action, #[CurrentUser] User $admin): RedirectResponse
    {
        if ($server->status !== ServerStatus::Active) {
            $this->toast('error', 'This action is not possible while the server is :status.', ['status' => __(ucfirst($server->status->value))]);

            return back();
        }

        try {
            $this->power->request($server, $action, $admin, $request->ip());
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements());

            return back();
        }

        $this->toast('info', $action->startedMessage());

        return back();
    }

    /**
     * Run the checks from inside the server again (docs/adr/0032 §6).
     */
    public function verify(Server $server, #[CurrentUser] User $admin): RedirectResponse
    {
        return $this->startTask($server, TaskType::Verify, $admin, [ServerStatus::Active], 'Checking the server…');
    }

    /**
     * Exempt the server from traffic quota and usage limit actions, or end
     * that (docs/adr/0039). Violations are still recorded.
     */
    public function usageExempt(Request $request, Server $server, #[CurrentUser] User $admin): RedirectResponse
    {
        $exempt = (bool) $request->validate(['usage_exempt' => ['required', 'boolean']])['usage_exempt'];

        if ($server->usage_exempt !== $exempt) {
            $server->forceFill(['usage_exempt' => $exempt])->save();
            AuditLog::record('server.usage_exempt_changed', $admin, $server, ['hostname' => $server->hostname, 'usage_exempt' => $exempt], $request->ip());
        }

        $this->toast('success', $exempt ? 'Exempt from usage limits.' : 'No longer exempt from usage limits.');

        return back();
    }

    /**
     * Turn anti-spoofing on (again) in the VM firewall: for adopted VMs, or
     * after the firewall was changed in Proxmox (docs/adr/0033). The VM can
     * then use only the addresses the panel records for it.
     */
    public function enableAntiSpoofing(Request $request, Server $server, #[CurrentUser] User $admin, NetworkConfig $network): RedirectResponse
    {
        if (! in_array($server->status, [ServerStatus::Active, ServerStatus::Suspended], true)) {
            $this->toast('error', 'This action is not possible while the server is :status.', ['status' => __(ucfirst($server->status->value))]);

            return back();
        }

        $addresses = $network->allowedAddresses($server);

        if ($addresses === []) {
            $this->toast('error', 'The server has no IP addresses in the panel, so the filter would cut it off. Add its addresses first.');

            return back();
        }

        try {
            DB::transaction(function () use ($request, $server, $admin, $addresses) {
                $this->tasks->start($server, TaskType::EnableAntiSpoofing, $admin, allowedFrom: [ServerStatus::Active, ServerStatus::Suspended]);
                AuditLog::record('server.anti_spoofing_enabled', $admin, $server, ['hostname' => $server->hostname, 'addresses' => $addresses], $request->ip());
            });
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements());

            return back();
        }

        $this->toast('info', 'Turning on anti-spoofing…');

        return back();
    }

    /**
     * Delete the half-built VM of a failed creation and create the server
     * again with the same VMID, addresses and MAC address (docs/adr/0032 §7).
     */
    public function rebuild(RebuildRequest $request, Server $server, #[CurrentUser] User $admin): RedirectResponse
    {
        if ($server->osTemplate !== null && ! $server->osTemplate->clonableOnto($server)) {
            $this->toast('error', ServerReinstaller::REMOTE_TEMPLATE);

            return back();
        }

        try {
            DB::transaction(function () use ($request, $server, $admin) {
                // The policy's conditions again under the server's lock: a failed or
                // stranded creation (TaskRunner refuses a server with a task running).
                $this->tasks->start($server, TaskType::Create, $admin, input: ['fresh' => true], allowedFrom: [
                    ServerStatus::Error, ServerStatus::Pending, ServerStatus::Provisioning, ServerStatus::Reinstalling, ServerStatus::Terminating,
                ], guard: function (Server $current): void {
                    if ($current->tasks()->latest('id')->first()?->type !== TaskType::Create) {
                        throw ProvisioningException::notWhile($current);
                    }
                });
                AuditLog::record('server.rebuilt', $admin, $server, ['hostname' => $server->hostname, 'vmid' => $server->vmid], $request->ip());
            });
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements());

            return back();
        }

        $this->toast('info', 'Rebuilding the server from scratch…');

        return back();
    }

    public function retry(Server $server, #[CurrentUser] User $admin): RedirectResponse
    {
        // Retry whatever left the server in error: a delete, a reinstall, a restore,
        // a rollback or (by default) the creation.
        $previous = $server->tasks()->latest('id')->first();
        $type = match ($previous?->type) {
            TaskType::Terminate => TaskType::Terminate,
            TaskType::Reinstall => TaskType::Reinstall,
            TaskType::RestoreBackup => TaskType::RestoreBackup,
            TaskType::RollbackSnapshot => TaskType::RollbackSnapshot,
            default => TaskType::Create,
        };

        $allowedFrom = $server->isStranded() ? [$server->status] : [ServerStatus::Error];

        // The same backup or snapshot again, and whether the server ran before the first attempt.
        if ($type === TaskType::RestoreBackup || $type === TaskType::RollbackSnapshot) {
            return $this->startTask($server, $type, $admin, $allowedFrom, 'Retrying…', input: array_intersect_key($previous->input ?? [], array_flip(['backup', 'snapshot', 'was_running', 'vm_missing'])));
        }

        if ($server->guest_type === GuestType::Lxc && $type === TaskType::Reinstall) {
            return $this->startTask($server, $type, $admin, $allowedFrom, 'Retrying…', secret: $previous->secret, input: $previous->input);
        }

        $input = match ($previous?->type) {
            TaskType::Create, TaskType::Reinstall => array_intersect_key($previous->input ?? [], array_flip(['fresh', 'previous_net0'])),
            TaskType::Terminate => array_intersect_key($previous->input ?? [], array_flip(['node_gone'])),
            default => null,
        };

        return $this->startTask($server, $type, $admin, $allowedFrom, 'Retrying…', input: $input);
    }

    public function reinstallContainer(ReinstallContainerRequest $request, Server $server, #[CurrentUser] User $admin, PasswordGenerator $passwords, ContainerCatalog $catalog): RedirectResponse
    {
        abort_unless($server->guest_type === GuestType::Lxc && $server->lxc_archive !== null && $server->billing_system_id === null, 403);

        $archive = $request->filled('lxc_template')
            ? $catalog->volume($server->node, $request->string('lxc_template')->toString())
                ?? throw ValidationException::withMessages(['lxc_template' => __(ContainerCatalog::UNAVAILABLE)])
            : $server->lxc_archive;

        return $this->startTask($server, TaskType::Reinstall, $admin, [ServerStatus::Active], 'Reinstalling the server…',
            function () use ($admin, $server, $archive, $request): void {
                AuditLog::record('server.reinstall_requested', $admin, $server, ['hostname' => $server->hostname, 'archive' => $archive], $request->ip());
            },
            secret: $passwords->generate(),
            input: ['lxc_reinstall' => (string) Str::uuid(), 'lxc_archive' => $archive],
        );
    }

    public function destroy(DestroyServerRequest $request, Server $server, #[CurrentUser] User $admin): RedirectResponse
    {
        // Its machine is gone for good: deleted from the panel alone (docs/adr/0057 §8).
        $nodeGone = $request->boolean('node_gone') && $server->onLostNode();

        return $this->startTask(
            $server,
            TaskType::Terminate,
            $admin,
            ServerStatus::terminatable(),
            'The server is being deleted.',
            function () use ($admin, $server, $request, $nodeGone): void {
                AuditLog::record('server.termination_requested', $admin, $server, ['hostname' => $server->hostname, ...($nodeGone ? ['node_gone' => true] : [])], $request->ip());
            },
            input: $nodeGone ? ['node_gone' => true] : null,
            redirectTo: route('admin.servers.show', $server),
        );
    }

    /**
     * Fetched by the page's Show button, so the password never becomes a page
     * prop (kept in the browser's history state) and the page is not reloaded.
     */
    public function revealPassword(Request $request, Server $server, #[CurrentUser] User $admin, ServerPasswords $passwords): JsonResponse
    {
        // Never kept by the browser or a proxy.
        return response()->json(['password' => $passwords->reveal($server, $admin, $request->ip())])
            ->header('Cache-Control', 'no-store, private');
    }

    public function reinstall(ReinstallRequest $request, Server $server, #[CurrentUser] User $admin, ServerReinstaller $reinstaller): RedirectResponse
    {
        try {
            $reinstaller->request($server, $request->osTemplate(), $request->sshKeys(), $admin, $request->ip(), $request->app(), $request->appInputs());
        } catch (AppNotEligible $e) {
            throw ValidationException::withMessages(['app' => $e->translatedMessage()]);
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements());

            return back();
        }

        $this->toast('info', 'Reinstalling the server…');

        return back();
    }

    public function changeHostname(HostnameRequest $request, Server $server, #[CurrentUser] User $admin, HostnameChanger $changer): RedirectResponse
    {
        try {
            $changer->request($server, $request->newHostname(), $request->reboot(), $admin, $request->ip());
        } catch (TaskAlreadyRunning $e) {
            $this->toast('error', $e->translatedMessage());

            return back();
        } catch (ProvisioningException $e) {
            throw ValidationException::withMessages(['hostname' => $e->translatedMessage()]);
        }

        $this->toast('info', 'Changing the hostname…');

        return back();
    }

    public function changeAddresses(AddressChangeRequest $request, Server $server, #[CurrentUser] User $admin, AddressChanger $changer): RedirectResponse
    {
        try {
            $changer->request($server, $request->toChange(), $admin, $request->ip());
        } catch (ProvisioningException $e) {
            if (! $e instanceof TaskAlreadyRunning && $server->status === ServerStatus::Active) {
                throw ValidationException::withMessages(['addresses' => $e->translatedMessage()]);
            }

            $this->toast('error', $e->translatedMessage());

            return back();
        }

        $this->toast('info', 'Updating the IP addresses…');

        return back();
    }

    public function reapplyAddresses(Request $request, Server $server, #[CurrentUser] User $admin, AddressChanger $changer): RedirectResponse
    {
        try {
            $changer->reapply($server, $admin, $request->ip());
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->translatedMessage());

            return back();
        }

        $this->toast('info', 'Applying the IP addresses again…');

        return back();
    }

    public function changeResources(ChangeResourcesRequest $request, Server $server, #[CurrentUser] User $admin, ResourceChanger $changer): RedirectResponse
    {
        try {
            $changer->request($server, $request->toChange(), $admin, $request->ip());
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements() ?: ['status' => __(ucfirst($server->status->value))]);

            return back();
        }

        $this->toast('info', 'Changing the resources…');

        return back();
    }

    /**
     * The package's resources again (docs/adr/0090); addresses are kept and the disk never shrinks.
     */
    public function resetLimits(Request $request, Server $server, #[CurrentUser] User $admin, ResourceChanger $changer): RedirectResponse
    {
        $change = EffectiveLimits::packageDefaults($server);

        if ($change === null) {
            $this->toast('error', 'The server has no package.');

            return back();
        }

        try {
            $changer->request($server, $change, $admin, $request->ip());
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements() ?: ['status' => __(ucfirst($server->status->value))]);

            return back();
        }

        $this->toast('info', 'Changing the resources…');

        return back();
    }

    public function resetPassword(Request $request, Server $server, #[CurrentUser] User $admin, ServerPasswords $passwords): RedirectResponse
    {
        if ($server->status !== ServerStatus::Active) {
            $this->toast('error', 'This action is not possible while the server is :status.', ['status' => __(ucfirst($server->status->value))]);

            return back();
        }

        try {
            $passwords->requestReset($server, $admin, $request->ip());
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements());

            return back();
        }

        $this->toast('info', 'Setting a new root password…');

        return back();
    }

    /**
     * @param  list<ServerStatus>  $allowedFrom
     * @param  (callable(): void)|null  $queued  run once the task is queued, e.g. to audit it
     * @param  array<string, mixed>|null  $input
     */
    private function startTask(Server $server, TaskType $type, User $admin, array $allowedFrom, string $message, ?callable $queued = null, #[SensitiveParameter] ?string $secret = null, ?array $input = null, ?string $redirectTo = null, ?Closure $guard = null): RedirectResponse
    {
        $redirect = $redirectTo === null ? back() : redirect()->to($redirectTo);

        if (! in_array($server->status, $allowedFrom, true)) {
            $this->toast('error', 'This action is not possible while the server is :status.', ['status' => __(ucfirst($server->status->value))]);

            return $redirect;
        }

        try {
            $this->tasks->start($server, $type, $admin, secret: $secret, input: $input, allowedFrom: $allowedFrom, guard: $guard);
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements());

            return $redirect;
        }

        if ($queued !== null) {
            $queued();
        }

        $this->toast('info', $message);

        return $redirect;
    }

    /**
     * @param  array<int, string>  $cardNetworks  "bridge|vlan" of each card, by its index
     * @return array{usable: list<array<string, mixed>>, refused: list<array{label: string, reason: string}>}
     */
    private function addressPools(Server $server, IpAllocator $ips, array $cardNetworks): array
    {
        return once(function () use ($server, $ips, $cardNetworks): array {
            ['usable' => $usable, 'refused' => $refused] = app(AddressPools::class)->for($server);
            $summaries = $ips->freeIpv4Summaries($usable, self::CHOOSABLE_ADDRESSES);

            return [
                'usable' => array_map(fn (IpPool $pool) => [
                    'value' => $pool->uuid,
                    'label' => "{$pool->name} ({$pool->network})",
                    'bridge' => $pool->bridge,
                    'vlan_tag' => $pool->vlan_tag,
                    'version' => $pool->version,
                    'card' => array_search(NetworkCards::key($pool), $cardNetworks, true),
                    // IPv6 pools make new addresses inside their network on demand.
                    'free' => $pool->version === IpVersion::V4 ? ($summaries[$pool->id]['free'] ?? 0) : null,
                    'addresses' => $pool->version === IpVersion::V4 ? ($summaries[$pool->id]['addresses'] ?? []) : [],
                ], $usable),
                'refused' => array_map(fn (array $entry) => [
                    'label' => "{$entry['pool']->name} ({$entry['pool']->network})",
                    'reason' => $entry['reason']->translatedMessage(),
                ], $refused),
            ];
        });
    }
}

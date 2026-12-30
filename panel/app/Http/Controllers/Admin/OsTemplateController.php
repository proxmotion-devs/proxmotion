<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Apps\AppSystems;
use App\Domain\Infrastructure\OsIcons;
use App\Domain\Infrastructure\OsReleaseCheck;
use App\Domain\Infrastructure\OsReleaseUnavailable;
use App\Domain\Infrastructure\TemplateNameGuess;
use App\Enums\NodeStatus;
use App\Enums\OsPlatform;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OsTemplateRequest;
use App\Models\AuditLog;
use App\Models\ContainerArchive;
use App\Models\ContainerTemplate;
use App\Models\OperatingSystem;
use App\Models\OperatingSystemVersion;
use App\Models\OsTemplate;
use App\Models\ProxmoxTemplate;
use App\Models\Server;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OsTemplateController extends Controller
{
    public function index(Request $request): Response
    {
        $section = match ($request->query('section')) {
            'lxc' => 'lxc',
            'systems' => 'systems',
            default => 'vm',
        };
        $proxmoxTemplates = ProxmoxTemplate::query()->inScope()
            ->with(['cluster:id,name', 'node:id,name'])
            ->withCount('osTemplates')
            ->orderBy('cluster_id')
            ->orderBy('vmid')
            ->get();
        $versions = AppSystems::all()->loadCount(['osTemplates', 'containerTemplates', 'apps']);
        // Apps ticked for any version of a system: what deleting it takes away.
        $systemApps = DB::table('app_recipe_operating_system_version')
            ->join('operating_system_versions', 'operating_system_versions.id', '=', 'app_recipe_operating_system_version.operating_system_version_id')
            ->selectRaw('operating_system_versions.operating_system_id as system_id, count(distinct app_recipe_operating_system_version.app_recipe_id) as apps')
            ->groupBy('operating_system_versions.operating_system_id')
            ->pluck('apps', 'system_id');

        return Inertia::render('admin/os-templates/Index', [
            'section' => $section,
            'iconPresets' => OsIcons::presets(),
            'containerTemplates' => fn () => $section !== 'lxc' ? [] : ContainerTemplate::query()->with(['archives' => fn ($archives) => $archives->select('container_archives.id')->whereHas('storage', fn ($storage) => $storage->inScope())])->orderBy('name')->orderBy('id')->get()
                ->map(fn (ContainerTemplate $template) => [
                    ...$template->only(['uuid', 'name', 'operating_system_version_id', 'is_active']),
                    'archive_ids' => $template->archives->modelKeys(),
                ]),
            'containerArchives' => fn () => $section !== 'lxc' ? [] : ContainerArchive::query()->whereHas('storage', fn ($storage) => $storage->inScope())->with(['storage.node' => fn ($node) => $node->withTrashed(), 'storage.node.cluster'])
                ->orderBy('volume')->orderBy('id')->get()->map(function (ContainerArchive $archive) {
                    $storage = $archive->storage;
                    $node = $storage->node;
                    $verified = $storage->is_available && ! $node->trashed() && $node->status === NodeStatus::Online
                        && $node->lxc_provisioning_enabled && $node->cluster->is_active && $node->cluster->last_sync_error === null;

                    return [
                        'id' => $archive->id,
                        'volume' => $archive->volume,
                        'status' => $verified ? $archive->status : ContainerArchive::UNVERIFIED,
                        'storage' => $storage->name,
                        'node_id' => $node->id,
                        'node' => $node->name,
                        'cluster' => $node->cluster->name,
                    ];
                }),
            'templates' => OsTemplate::query()
                ->with(['proxmoxTemplates:id', 'osVersion.operatingSystem'])
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
                ->map(fn (OsTemplate $template) => [
                    'uuid' => $template->uuid,
                    'name' => $template->name,
                    'operating_system_version_id' => $template->operating_system_version_id,
                    'distribution' => $template->distribution,
                    'version' => $template->version,
                    'platform' => $template->platform->value,
                    'is_active' => $template->is_active,
                    'clone_mode' => $template->clone_mode->value,
                    'sort_order' => $template->sort_order,
                    'icon' => OsIcons::forTemplate($template),
                    ...$template->only(['icon_source', 'icon_value']),
                    'proxmox_template_ids' => $template->proxmoxTemplates->pluck('id'),
                ]),
            'proxmoxTemplates' => $proxmoxTemplates->map(fn (ProxmoxTemplate $template) => [
                'id' => $template->id,
                'vmid' => $template->vmid,
                'name' => $template->name,
                'cluster' => $template->cluster->name,
                'node' => $template->node->name,
            ])->values(),
            // Templates no OS template uses yet, one entry per name (the same
            // image on several nodes or clusters), with a guess to start from.
            'found' => $proxmoxTemplates->filter(fn (ProxmoxTemplate $template) => $template->os_templates_count === 0)
                ->groupBy(fn (ProxmoxTemplate $template) => $template->name ?? "#{$template->vmid}")
                ->map(function ($group, string $name) use ($versions) {
                    $guess = TemplateNameGuess::fromName($group->first()?->name);
                    $version = self::guessedVersion($guess, $versions);

                    return [
                        'name' => $name,
                        'proxmox_template_ids' => $group->pluck('id')->values(),
                        'places' => $group->map(fn (ProxmoxTemplate $template) => "{$template->cluster->name} / {$template->node->name} #{$template->vmid}")->values(),
                        'guess' => [
                            'name' => $guess['name'],
                            'operating_system_version_id' => $version?->id,
                            'platform' => $version?->operatingSystem->platform->value ?? match ($guess['distribution']) {
                                '' => null,
                                'windows' => OsPlatform::Windows->value,
                                default => OsPlatform::Linux->value,
                            },
                        ],
                    ];
                })
                ->values(),
            // The administrators' operating systems and versions (docs/adr/0026).
            'systems' => OperatingSystem::query()->orderBy('sort_order')->orderBy('name')->get()->map(fn (OperatingSystem $system) => [
                'id' => $system->id,
                'name' => $system->name,
                'platform' => $system->platform->value,
                'kernel_family' => $system->kernel_family->value,
                'icon' => OsIcons::forSystem($system),
                ...$system->only(['icon_source', 'icon_value']),
                'supports_lxc' => $system->supportsContainers(),
                'apps' => (int) $systemApps->get($system->id, 0),
                'versions' => $versions->where('operating_system_id', $system->id)->map(fn (OperatingSystemVersion $version) => [
                    'id' => $version->id,
                    'version' => $version->version,
                    'templates' => (int) $version->getAttribute('os_templates_count') + (int) $version->getAttribute('container_templates_count'),
                    'apps' => (int) $version->getAttribute('apps_count'),
                ])->values(),
            ]),
        ]);
    }

    /**
     * The listed version a template name points to: the system the guess
     * names, and the same version or the one it is a point release of.
     *
     * @param  array{name: string, distribution: string, version: string}  $guess
     * @param  Collection<int, OperatingSystemVersion>  $versions
     */
    private static function guessedVersion(array $guess, Collection $versions): ?OperatingSystemVersion
    {
        if ($guess['distribution'] === '') {
            return null;
        }

        return $versions->first(fn (OperatingSystemVersion $version) => AppSystems::osReleaseId($version->operatingSystem->slug, $version->operatingSystem->name) === $guess['distribution']
            && ($guess['version'] === $version->version || str_starts_with($guess['version'], $version->version.'.')));
    }

    /**
     * /etc/os-release of a running server of the template, compared with it
     * (docs/adr/0024 §8). Only reads: the administrator saves the suggestion
     * through the edit form.
     */
    public function osRelease(Request $request, OsTemplate $osTemplate, OsReleaseCheck $check): JsonResponse
    {
        abort_if($osTemplate->platform === OsPlatform::Windows, 422, __('Windows has no /etc/os-release.'));

        $servers = $check->servers($osTemplate);
        $wanted = $request->query('server');
        $server = is_string($wanted) ? $servers->firstWhere('uuid', $wanted) : $servers->first();

        if ($server === null) {
            return response()->json(['message' => __('No running server uses this template yet. Create one from it, for example a test server, and check again.'), 'no_server' => true], 422);
        }

        try {
            $release = $check->read($server);
        } catch (OsReleaseUnavailable $e) {
            return response()->json(['message' => $e->translatedMessage(), 'server' => $server->uuid, 'servers' => self::serverOptions($servers)], 422);
        }

        return response()->json([
            'server' => $server->uuid,
            'servers' => self::serverOptions($servers),
            'os_release' => $release->toArray(),
            ...$check->compare($osTemplate, $release),
        ]);
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @return list<array{value: string, label: string}>
     */
    private static function serverOptions(Collection $servers): array
    {
        return array_values($servers->map(fn (Server $server) => [
            'value' => $server->uuid,
            'label' => $server->is_test ? "{$server->hostname} (".__('test server').')' : $server->hostname,
        ])->all());
    }

    public function store(OsTemplateRequest $request): RedirectResponse
    {
        $template = DB::transaction(function () use ($request) {
            $template = OsTemplate::create([...$request->templateData(), ...$request->iconData()]);
            $template->proxmoxTemplates()->sync($request->array('proxmox_template_ids'));
            AuditLog::record('os_template.created', $request->user(), $template, ['name' => $template->name], $request->ip());

            return $template;
        });

        // What to do next: a Linux template is confirmed against a server built from it (docs/adr/0024 §8).
        $this->toast('success', $template->platform === OsPlatform::Linux
            ? 'OS template created. Create a server from it, then use Check against a server to confirm the system.'
            : 'OS template created.');

        return to_route('admin.os-templates.index');
    }

    public function update(OsTemplateRequest $request, OsTemplate $osTemplate, #[CurrentUser] User $admin): RedirectResponse
    {
        $cloneMode = $osTemplate->clone_mode;

        DB::transaction(function () use ($request, $osTemplate) {
            $osTemplate->update([...$request->templateData(), ...$request->iconData()]);
            $osTemplate->proxmoxTemplates()->sync($request->array('proxmox_template_ids'));
            AuditLog::record('os_template.updated', $request->user(), $osTemplate, ['name' => $osTemplate->name], $request->ip());
        });

        // How new servers are cloned (docs/adr/0027).
        if ($osTemplate->clone_mode !== $cloneMode) {
            AuditLog::record('os_template.clone_mode_changed', $admin, $osTemplate, [
                'name' => $osTemplate->name,
                'before' => $cloneMode->value,
                'after' => $osTemplate->clone_mode->value,
            ], $request->ip());
        }

        $this->toast('success', 'OS template updated.');

        return to_route('admin.os-templates.index');
    }

    public function destroy(Request $request, OsTemplate $osTemplate): RedirectResponse
    {
        // Packages would silently allow every template (docs/adr/0040).
        $packages = $osTemplate->packages()->count();

        if ($packages > 0) {
            $this->toast('error', ':count packages use this OS template. Remove it from them first.', ['count' => (string) $packages]);

            return back();
        }

        AuditLog::record('os_template.deleted', $request->user(), $osTemplate, ['name' => $osTemplate->name], $request->ip());
        $osTemplate->delete();

        $this->toast('success', 'OS template deleted.');

        return to_route('admin.os-templates.index');
    }
}

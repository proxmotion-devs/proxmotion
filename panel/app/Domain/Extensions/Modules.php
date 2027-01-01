<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Domain\Access\AccessScope;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Extension;
use App\Models\ExtensionVersion;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/** @phpstan-import-type Page from ModuleManifest */
final readonly class Modules
{
    public function __construct(private Extensions $extensions) {}

    /** @return list<array{name:string, text:string, href:string}> */
    public function widgets(User $user): array
    {
        if (! $user->hasPermission(Permission::ModulesUse)) {
            return [];
        }
        $widgets = [];
        $extensions = Extension::query()->installed()->whereNull('disabled_at')
            ->whereHas('moduleValues', fn ($query) => $query->where('user_id', $user->id))
            ->with(['currentVersion' => fn ($query) => $query->select(ExtensionVersion::LISTED)])->orderBy('name')->get();
        foreach ($extensions as $extension) {
            if (! $extension->admits($user)) {
                continue;
            }
            $module = $this->runs($extension, true)?->module;
            if ($module === null || $module->widget === null || ! array_all($module->permissions, $user->hasPermission(...))) {
                continue;
            }
            $value = (new ModuleStore($extension, $user->id))->get($module->widget);
            if (is_string($value) && trim($value) !== '') {
                $widgets[] = ['name' => $extension->name, 'text' => mb_substr($value, 0, 240), 'href' => self::href($extension, $module->pages[0]['path'])];
            }
        }

        return $widgets;
    }

    public function runHourly(ExtensionProcess $process, ExtensionPackages $packages): int
    {
        $failures = 0;
        foreach (Extension::query()->installed()->whereNull('disabled_at')->whereNotNull('module_scheduler_id')->lazyById() as $extension) {
            $user = User::query()->find($extension->module_scheduler_id);
            if ($user === null || ! $extension->admits($user) || $user->isDisabled() || ! $user->isOwner() || ! $user->hasPermission(Permission::ModulesUse)
                || ! $user->hasPermission(Permission::ModulesAct) || ! Cache::add('module-hour:'.$extension->id.':'.intdiv(now()->getTimestamp(), 3600), true, 7200)) {
                continue;
            }
            $status = 502;
            try {
                $manifest = $this->open($extension)->manifest;
                $module = $manifest->module ?? abort(404);
                $name = $module->schedule ?? abort(404);
                $services = new ModuleServices($user, $module, new ModuleStore($extension, $user->id), true);
                $answer = AccessScope::using(AccessScope::for($user), fn () => $process->call(
                    $packages->path($extension->key, $manifest->version), $manifest, $services,
                    ['name' => $name, 'manage' => true, 'params' => []], 'POST', null,
                ));
                $status = $answer['status'];
            } catch (Throwable) {
                // Never log a module response or remote diagnostics.
            }
            $ok = $status >= 200 && $status < 300;
            $failures += (int) ! $ok;
            AuditLog::record('module.scheduled', $user, $extension, ['module' => $extension->key, 'result' => $status], result: $ok ? 'succeeded' : 'failed');
        }

        return $failures;
    }

    /** @return list<array<string, mixed>> */
    public function menu(?User $user = null): array
    {
        $items = [];
        $extensions = Extension::query()->installed()->whereNull('disabled_at')->orderBy('name')
            ->with(['currentVersion' => fn ($query) => $query->select(ExtensionVersion::LISTED)])->get();
        foreach ($extensions as $extension) {
            if ($user !== null && ! $extension->admits($user)) {
                continue;
            }
            $pages = [];
            $manifest = $this->runs($extension, true);
            foreach ($manifest->module->pages ?? [] as $page) {
                if ($page['nav']) {
                    $pages[] = ['title' => self::title($page), 'href' => self::href($extension, $page['path'])];
                }
            }
            if ($manifest !== null && $pages !== []) {
                $items[] = ['key' => $extension->key, 'name' => $manifest->name, 'pages' => $pages];
            }
        }

        return $items;
    }

    /** @return list<array{title:string,href:string}> */
    public function links(User $user, Server|Node|null $resource): array
    {
        if ($resource !== null && ! AccessScope::for($user)->allows($resource)) {
            return [];
        }
        $placement = $resource instanceof Server ? 'server' : ($resource instanceof Node ? 'node' : 'settings');
        if (! $user->hasPermission(Permission::ModulesUse) || ! $user->hasPermission(self::permission($placement))) {
            return [];
        }
        $links = [];
        foreach (Extension::query()->installed()->whereNull('disabled_at')->orderBy('name')
            ->with(['currentVersion' => fn ($query) => $query->select(ExtensionVersion::LISTED)])->get() as $extension) {
            $manifest = $this->runs($extension, true);
            if (! $extension->admits($user)) {
                continue;
            }
            foreach ($manifest->module->pages ?? [] as $page) {
                if ($page['placement'] !== $placement) {
                    continue;
                }
                $url = self::href($extension, $page['path']);
                if ($resource !== null) {
                    $node = $resource instanceof Server ? $resource->node_id : $resource->id;
                    if (! in_array($node, $extension->module_nodes ?? [], true)) {
                        continue;
                    }
                    $url .= '?resource='.rawurlencode($resource->uuid);
                }
                $links[] = ['title' => $extension->name.' · '.self::title($page), 'href' => $url];
            }
        }

        return $links;
    }

    private static function permission(string $placement): Permission
    {
        return match ($placement) {
            'server' => Permission::ServersView,
            'node' => Permission::NodesView,
            'settings' => Permission::SettingsView,
            default => abort(404),
        };
    }

    public function open(Extension $extension): ExtensionPackage
    {
        $extension->loadMissing(['currentVersion' => fn ($query) => $query->select(ExtensionVersion::LISTED)]);

        try {
            $package = $this->runs($extension, false) === null || $extension->currentVersion === null
                ? null : $this->extensions->checked($extension->currentVersion, $extension->key);
        } catch (Throwable) {
            $package = null;
        }

        return $package ?? abort(404);
    }

    /** The menu is on every page, so it reads only the manifest the database keeps; opening a page checks the files. */
    private function runs(Extension $extension, bool $menu): ?ExtensionManifest
    {
        try {
            $version = $extension->currentVersion;
            $manifest = $version?->parsedManifest();
            if ($version === null || $manifest?->module === null) {
                return null;
            }
            $this->extensions->checkRun($extension, $version, $manifest, $menu);

            return $manifest;
        } catch (Throwable) {
            // A broken installation must not prevent the rest of the panel from opening.
            return null;
        }
    }

    /** @return array<string, mixed> */
    public function page(Extension $extension, string $path, User $user, mixed $resource = null): array
    {
        abort_unless($extension->admits($user), 403);
        $manifest = $this->open($extension)->manifest;
        $current = null;
        $pages = [];
        foreach ($manifest->module->pages ?? [] as $page) {
            $item = ['key' => $page['key'], 'path' => $page['path'], 'title' => self::title($page)];
            if ($page['path'] === $path) {
                $current = $item;
                $placement = $page['placement'];
                if ($placement !== null) {
                    abort_unless($user->hasPermission(self::permission($placement)), 403);
                }
                if ($resource !== null) {
                    abort_unless(is_string($resource) && Str::isUuid($resource), 404);
                    $nodes = Node::query()->inScope()->whereIn('id', $extension->module_nodes ?? []);
                    $found = match ($placement) {
                        'server' => Server::query()->inScope()->whereIn('node_id', $nodes->select('id'))->where('uuid', $resource)->exists(),
                        'node' => $nodes->where('uuid', $resource)->exists(),
                        default => false,
                    };
                    abort_unless($found, 404);
                    $current['resource'] = ['type' => $placement, 'uuid' => $resource];
                }
            }
            if ($page['nav']) {
                $pages[] = [...$item, 'href' => self::href($extension, $page['path']), 'current' => $page['path'] === $path];
            }
        }
        abort_if($current === null, 404);
        $base = self::href($extension, '/');

        return [
            'module' => ['key' => $extension->key, 'name' => $manifest->name, 'version' => $manifest->version, 'publisher' => $manifest->publisher],
            'page' => $current, 'pages' => $pages,
            'frame' => route('admin.modules.frame', [$extension, $current['key']], false),
            'base' => $base, 'api' => $base.'/-/api',
            'user' => ['name' => $user->name, 'locale' => app()->getLocale(), 'act' => $user->hasPermission(Permission::ModulesAct)],
        ];
    }

    /** @param Page $page */
    private static function title(array $page): string
    {
        return $page['title'][app()->getLocale()] ?? $page['title']['en'];
    }

    private static function href(Extension $extension, string $path): string
    {
        return route('admin.modules.show', $extension, false).($path === '/' ? '' : $path);
    }
}

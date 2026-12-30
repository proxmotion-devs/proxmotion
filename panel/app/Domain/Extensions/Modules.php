<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Enums\Permission;
use App\Models\Extension;
use App\Models\ExtensionVersion;
use App\Models\User;
use Throwable;

/** @phpstan-import-type Page from ModuleManifest */
final readonly class Modules
{
    public function __construct(private Extensions $extensions) {}

    /** @return list<array<string, mixed>> */
    public function menu(): array
    {
        $items = [];
        $extensions = Extension::query()->installed()->whereNull('disabled_at')->orderBy('name')
            ->with(['currentVersion' => fn ($query) => $query->select(ExtensionVersion::LISTED)])->get();
        foreach ($extensions as $extension) {
            $package = $this->available($extension, true);
            if ($package === null) {
                continue;
            }
            $pages = [];
            foreach ($package->manifest->module->pages ?? [] as $page) {
                if ($page['nav']) {
                    $pages[] = ['title' => self::title($page), 'href' => self::href($extension, $page['path'])];
                }
            }
            if ($pages !== []) {
                $items[] = ['key' => $extension->key, 'name' => $package->manifest->name, 'pages' => $pages];
            }
        }

        return $items;
    }

    public function open(Extension $extension): ExtensionPackage
    {
        $extension->loadMissing(['currentVersion' => fn ($query) => $query->select(ExtensionVersion::LISTED)]);

        return $this->available($extension, false) ?? abort(404);
    }

    private function available(Extension $extension, bool $menu): ?ExtensionPackage
    {
        try {
            $version = $extension->currentVersion;
            $manifest = $version?->parsedManifest();
            if ($version === null || $manifest?->module === null || ($menu && ! array_any($manifest->module->pages, fn (array $page): bool => $page['nav']))) {
                return null;
            }
            $this->extensions->checkRun($extension, $version, $manifest, $menu);

            return $this->extensions->checked($version, $extension->key, ! $menu);
        } catch (Throwable) {
            // A broken installation must not prevent the rest of the panel from opening.
            return null;
        }
    }

    /** @return array<string, mixed> */
    public function page(Extension $extension, string $path, User $user): array
    {
        $manifest = $this->open($extension)->manifest;
        $current = null;
        $pages = [];
        foreach ($manifest->module->pages ?? [] as $page) {
            $item = ['key' => $page['key'], 'path' => $page['path'], 'title' => self::title($page)];
            if ($page['path'] === $path) {
                $current = $item;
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

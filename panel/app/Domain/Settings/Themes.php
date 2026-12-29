<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Models\User;
use App\Support\ThemeBuild;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/** @phpstan-import-type Definition from ThemeSettings */
final class Themes
{
    public function __construct(private ThemePackages $packages) {}

    public function directory(string $key): string
    {
        return ThemeBuild::directory($key, public_path());
    }

    private function available(string $key, bool $refresh = false): bool
    {
        if ($key === 'default') {
            return true;
        }
        if (str_contains($key, '@')) {
            return $this->packages->installed($key, $refresh) !== null;
        }
        $build = $this->directory($key);
        if ($build === 'build') {
            return false;
        }
        $manifest = json_decode((string) file_get_contents(public_path($build.'/manifest.json')), true);
        if (! is_array($manifest)) {
            return false;
        }
        foreach (['resources/js/app.ts', 'resources/css/app.css'] as $entry) {
            $file = $manifest[$entry]['file'] ?? null;
            if (! is_string($file) || ! is_file(public_path($build.'/'.$file))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The theme pages are built with: the user's own choice while it is still
     * deployed and complete, else the panel-wide one (docs/adr/0067 §4).
     * Guests always get the panel-wide one.
     *
     * @phpstan-impure Reads the current selection, recovery override and files.
     */
    public function active(?User $user = null): string
    {
        return $this->activeSelection($user)['key'];
    }

    /** @return array{key:string,package:array<string,mixed>|null} */
    public function activeSelection(?User $user = null): array
    {
        if (! config('proxmotion.force_default')) {
            foreach (array_unique(array_filter([$user?->theme, PanelSettings::theme()])) as $key) {
                if (str_contains($key, '@')) {
                    $package = $this->packages->installed($key);
                    if ($package !== null) {
                        return ['key' => $key, 'package' => $package];
                    }
                } elseif ($this->available($key)) {
                    return ['key' => $key, 'package' => null];
                }
            }
        }

        return ['key' => 'default', 'package' => null];
    }

    /**
     * The themes an administrator may choose for themself: deployed and complete.
     *
     * @return list<array{key: string, name: string, version: string|null, preview: string|null}>
     */
    public function choices(): array
    {
        if (config('proxmotion.force_default')) {
            return [['key' => 'default', 'name' => 'Default', 'version' => null, 'preview' => null]];
        }

        $choices = [];
        foreach ($this->listing() as $item) {
            if ($item['available'] === true) {
                $choices[] = ['key' => (string) $item['key'], 'name' => (string) $item['name'], 'version' => is_string($item['version']) ? $item['version'] : null, 'preview' => is_string($item['preview']) ? $item['preview'] : null];
            }
        }

        return $choices;
    }

    /**
     * @param  array<string,mixed>|null  $data
     * @return array{digest:string,appearance:string}|array{styles:list<string>,script:string,digest:string}|null
     */
    public function entries(?array $data, bool $personal = false): ?array
    {
        if (! $data) {
            return null;
        }
        if ($data['format'] === AppearanceTheme::FORMAT) {
            return ['digest' => $data['digest'], 'appearance' => AppearanceTheme::css($data['appearance'])];
        }
        $route = $personal ? 'theme.personal-asset' : 'theme.asset';
        $url = fn (string $file): string => route($route, [$data['id'], $data['version'], $data['digest'], $file], false);

        return ['digest' => $data['digest'], 'styles' => array_values(array_map($url, $data['styles'])), 'script' => $url($data['script'])];
    }

    /**
     * What a selection of activeSelection() lets its users adjust (docs/adr/0113).
     *
     * @param  array<string,mixed>|null  $package
     * @return list<array<string,mixed>>
     *
     * @phpstan-return list<Definition>
     */
    public function settings(string $key, ?array $package): array
    {
        if (isset($package['script'])) {
            return ThemeSettings::definitions($package['settings'] ?? []);
        }
        // An appearance package only recolours the default build.
        $path = public_path($this->directory($package === null ? $key : 'default').'/theme.json');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return ThemeSettings::definitions(is_array($data) ? ($data['settings'] ?? []) : []);
    }

    /** @return list<array<string,mixed>> */
    public function listing(bool $withUsage = false): array
    {
        $keys = ThemeBuild::BUILTIN;
        foreach ([public_path('build/themes'), $this->packages->root()] as $dir) {
            foreach (glob($dir.'/*', GLOB_ONLYDIR) ?: [] as $path) {
                $keys[] = basename($path);
            }
        }
        $usage = $withUsage
            ? User::query()->whereIn('theme', $keys)->groupBy('theme')->selectRaw('theme, count(*) as total')->pluck('total', 'theme')
            : collect();
        $items = [];
        foreach (array_unique($keys) as $key) {
            $package = $this->packages->validKey($key);
            $data = $this->packages->installed($key);
            if (! $package && ($key === 'default' || $this->directory($key) !== 'build')) {
                $path = public_path($this->directory($key).'/theme.json');
                if (is_file($path)) {
                    $data = json_decode((string) file_get_contents($path), true);
                }
            }
            $items[] = [
                'key' => $key,
                'name' => $key === 'default' ? 'Default' : ($data['name'] ?? ucfirst($key)),
                'version' => $data['version'] ?? null,
                'parent' => $data['extends'] ?? null,
                'publisher' => $data['publisher'] ?? null,
                'package' => $package,
                'available' => $package ? $data !== null : $this->available($key),
                'preview' => $package && isset($data['files']['preview.png'])
                    ? route('theme.preview', [$data['id'], $data['version'], $data['digest']], false)
                    : null,
                ...($withUsage ? ['affectedUsers' => (int) $usage->get($key, 0)] : []),
            ];
        }

        return $items;
    }

    public function verifySelection(string $key): bool
    {
        return $this->available($key, refresh: true);
    }

    public function change(string $key, bool $remove): void
    {
        if ($remove) {
            if ($this->packages->validKey($key) && $key !== PanelSettings::theme() && $key !== $this->active() && is_dir($this->packages->root().'/'.$key) && File::deleteDirectory($this->packages->root().'/'.$key)) {
                // Those who chose it follow the panel-wide theme again.
                User::query()->where('theme', $key)->update(['theme' => null]);

                return;
            }
        } elseif (($key === 'default' || ! config('proxmotion.force_default')) && $this->verifySelection($key)) {
            PanelSettings::selectTheme($key);

            return;
        }
        throw ValidationException::withMessages(['theme' => __('This theme is unavailable or protected.')]);
    }
}

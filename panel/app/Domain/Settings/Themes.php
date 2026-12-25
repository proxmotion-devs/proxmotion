<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Models\User;
use App\Support\ThemeBuild;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

final class Themes
{
    public function __construct(private ThemePackages $packages) {}

    public function directory(string $key): string
    {
        return ThemeBuild::directory($key, public_path());
    }

    private function available(string $key, bool $complete = false): bool
    {
        if ($key === 'default') {
            return true;
        }
        if (str_contains($key, '@')) {
            return $this->packages->installed($key, $complete) !== null;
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
        if (config('proxmotion.force_default')) {
            return 'default';
        }
        if ($user?->theme !== null && $this->available($user->theme, true)) {
            return $user->theme;
        }
        $key = PanelSettings::theme();

        return $this->available($key) ? $key : 'default';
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

    /** @return array{digest:string,appearance:string}|array{styles:list<string>,script:string,digest:string}|null */
    public function entries(string $key, bool $personal = false): ?array
    {
        $data = $this->packages->installed($key);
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

    /** @return list<array<string,mixed>> */
    public function listing(): array
    {
        $keys = ['default', 'harbor'];
        foreach ([public_path('build/themes'), $this->packages->root()] as $dir) {
            foreach (glob($dir.'/*', GLOB_ONLYDIR) ?: [] as $path) {
                $keys[] = basename($path);
            }
        }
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
                'available' => $this->available($key, true),
                'preview' => $package && isset($data['files']['preview.png'])
                    && is_file($preview = $this->packages->root().'/'.$key.'/preview.png')
                    && filesize($preview) <= 524288 && hash_file('sha256', $preview) === $data['files']['preview.png']
                    ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($preview))
                    : null,
            ];
        }

        return $items;
    }

    public function change(string $key, bool $remove): void
    {
        if ($remove) {
            if ($this->packages->validKey($key) && $key !== PanelSettings::theme() && $key !== $this->active() && is_dir($this->packages->root().'/'.$key) && File::deleteDirectory($this->packages->root().'/'.$key)) {
                // Those who chose it follow the panel-wide theme again.
                User::query()->where('theme', $key)->update(['theme' => null]);

                return;
            }
        } elseif (($key === 'default' || ! config('proxmotion.force_default')) && $this->available($key, true)) {
            PanelSettings::selectTheme($key);

            return;
        }
        throw ValidationException::withMessages(['theme' => __('This theme is unavailable or protected.')]);
    }
}

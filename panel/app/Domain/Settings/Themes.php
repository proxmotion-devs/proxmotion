<?php

declare(strict_types=1);

namespace App\Domain\Settings;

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

    /** @phpstan-impure Reads the current selection, recovery override and files. */
    public function active(): string
    {
        if (config('proxmotion.force_default')) {
            return 'default';
        }
        $key = PanelSettings::theme();

        return $this->available($key) ? $key : 'default';
    }

    /** @return array{styles:list<string>,script:string,digest:string}|null */
    public function entries(string $key): ?array
    {
        $data = $this->packages->installed($key);
        if (! $data) {
            return null;
        }
        $url = fn (string $file): string => route('theme.asset', [$data['id'], $data['version'], $data['digest'], $file], false);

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
                return;
            }
        } elseif (($key === 'default' || ! config('proxmotion.force_default')) && $this->available($key, true)) {
            PanelSettings::selectTheme($key);

            return;
        }
        throw ValidationException::withMessages(['theme' => __('This theme is unavailable or protected.')]);
    }
}

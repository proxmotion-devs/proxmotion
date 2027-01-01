<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Models\OperatingSystem;
use App\Models\OsTemplate;
use App\Support\Images\ImageMetadata;
use App\Support\Images\SvgSanitizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The icons of operating systems and OS templates (docs/adr/0114): a
 * template's own, else its system's, else the built-in one of the
 * distribution, else none and the page shows a generic symbol.
 */
final class OsIcons
{
    public const array SOURCES = ['preset', 'upload', 'url'];

    /** The built-in icons in public/images/os, by the os-release ID they belong to. */
    public const array PRESETS = [
        'almalinux' => 'AlmaLinux',
        'arch' => 'Arch Linux',
        'centos' => 'CentOS',
        'debian' => 'Debian',
        'fedora' => 'Fedora',
        'freebsd' => 'FreeBSD',
        'kali' => 'Kali Linux',
        'linuxmint' => 'Linux Mint',
        'opensuse' => 'openSUSE',
        'ol' => 'Oracle Linux',
        'rhel' => 'Red Hat Enterprise Linux',
        'rocky' => 'Rocky Linux',
        'ubuntu' => 'Ubuntu',
        'windows' => 'Windows',
    ];

    public const string DIRECTORY = 'os-icons';

    public const string FILE_PATTERN = '[A-Za-z0-9]{40}\.(svg|png|webp)';

    public const array TYPES = ['svg' => 'image/svg+xml', 'png' => 'image/png', 'webp' => 'image/webp'];

    /** @return array{url: string|null, fallback: string|null} `fallback` is the built-in icon for a picture that cannot be loaded */
    public static function forTemplate(OsTemplate $template): array
    {
        $system = $template->osVersion?->operatingSystem;
        $builtIn = self::builtIn($template->distribution, $template->platform->value === 'windows');

        return [
            'url' => self::url($template->icon_source, $template->icon_value)
                ?? self::url($system?->icon_source, $system?->icon_value)
                ?? $builtIn,
            'fallback' => $builtIn,
        ];
    }

    /** @return array{url: string|null, fallback: string|null} */
    public static function forSystem(OperatingSystem $system): array
    {
        $builtIn = self::builtIn($system->slug, $system->platform->value === 'windows');

        return ['url' => self::url($system->icon_source, $system->icon_value) ?? $builtIn, 'fallback' => $builtIn];
    }

    /** @return list<array{value: string, label: string, url: string}> */
    public static function presets(): array
    {
        return array_map(
            static fn (string $key, string $name): array => ['value' => $key, 'label' => $name, 'url' => self::presetUrl($key)],
            array_keys(self::PRESETS), self::PRESETS,
        );
    }

    private static function url(?string $source, ?string $value): ?string
    {
        return match (true) {
            $value === null => null,
            $source === 'preset' => isset(self::PRESETS[$value]) ? self::presetUrl($value) : null,
            $source === 'upload' => preg_match('/\A'.self::FILE_PATTERN.'\z/', $value) === 1 ? route('os-icon', $value) : null,
            $source === 'url' => filter_var($value, FILTER_VALIDATE_URL) !== false && str_starts_with(strtolower($value), 'https://') ? $value : null,
            default => null,
        };
    }

    /** The slug as it is, without the number of a second system of that name, or its family of names. */
    private static function builtIn(string $slug, bool $windows): ?string
    {
        $base = (string) preg_replace('/-\d+\z/', '', $slug);
        $key = match (true) {
            isset(self::PRESETS[$base]) => $base,
            str_starts_with($base, 'opensuse-') => 'opensuse',
            $windows => 'windows',
            default => null,
        };

        return $key === null ? null : self::presetUrl($key);
    }

    private static function presetUrl(string $key): string
    {
        return asset('images/os/'.$key.'.svg');
    }

    /**
     * An uploaded picture as it is stored: an SVG cleaned, the others without
     * their metadata. Null for anything else.
     *
     * @return array{extension: string, bytes: string}|null
     */
    public static function prepare(UploadedFile $file): ?array
    {
        $bytes = (string) $file->get();
        $type = (string) $file->getMimeType();
        $extension = array_search($type, self::TYPES, true);

        if ($extension === 'png' || $extension === 'webp') {
            $size = @getimagesizefromstring($bytes);
            $clean = $size !== false && $size[0] >= 16 && $size[1] >= 16 && $size[0] <= 1024 && $size[1] <= 1024
                ? ImageMetadata::strip($bytes, $type)
                : null;
        } else {
            // Without an XML declaration an SVG is often recognised as plain text.
            $extension = 'svg';
            $clean = SvgSanitizer::clean($bytes);
        }

        return $clean === null ? null : ['extension' => $extension, 'bytes' => $clean];
    }

    /** @param array{extension: string, bytes: string} $icon */
    public static function store(array $icon): ?string
    {
        // Random, so a new picture has a new address and may be cached for good.
        $file = Str::random(40).'.'.$icon['extension'];

        return Storage::disk('local')->put(self::DIRECTORY.'/'.$file, $icon['bytes']) ? $file : null;
    }

    public static function delete(string $file): void
    {
        if (preg_match('/\A'.self::FILE_PATTERN.'\z/', $file) === 1) {
            Storage::disk('local')->delete(self::DIRECTORY.'/'.$file);
        }
    }
}

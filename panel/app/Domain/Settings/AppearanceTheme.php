<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use Illuminate\Validation\ValidationException;

final class AppearanceTheme
{
    public const FORMAT = 'appearance-v1';

    private const FONTS = [
        'system' => 'system-ui, sans-serif',
        'serif' => 'ui-serif, Georgia, serif',
        'monospace' => 'ui-monospace, monospace',
    ];

    private const RADII = ['compact' => '0.25rem', 'rounded' => '0.625rem', 'soft' => '0.875rem'];

    /** @param array<string,mixed> $manifest */
    public static function validate(array $manifest): void
    {
        $appearance = $manifest['appearance'] ?? null;
        if (array_diff(array_keys($manifest), ['format', 'id', 'name', 'version', 'appearance'])
            || ! is_array($appearance) || $appearance === []
            || array_diff(array_keys($appearance), ['light', 'dark', 'font', 'radius'])) {
            self::invalid();
        }

        foreach (['light', 'dark'] as $mode) {
            if (array_key_exists($mode, $appearance)
                && (! is_string($appearance[$mode]) || ! preg_match('/\A#[0-9a-fA-F]{6}\z/', $appearance[$mode]))) {
                self::invalid();
            }
        }
        foreach (['font' => self::FONTS, 'radius' => self::RADII] as $key => $options) {
            if (array_key_exists($key, $appearance)
                && (! is_string($appearance[$key]) || ! isset($options[$appearance[$key]]))) {
                self::invalid();
            }
        }
    }

    /** @param array<string,mixed> $appearance Validated by validate(). */
    public static function css(array $appearance): string
    {
        $font = isset($appearance['font']) ? 'font-family:'.self::FONTS[$appearance['font']].';' : '';
        $radius = isset($appearance['radius']) ? '--radius:'.self::RADII[$appearance['radius']].';' : '';
        $light = isset($appearance['light']) ? self::accent($appearance['light']) : '';
        $dark = isset($appearance['dark']) ? self::accent($appearance['dark']) : '';

        return 'body{'.$font.'}html:root{'.$radius.'}html:not(.dark){'.$light.'}html.dark{'.$dark.'}';
    }

    private static function accent(string $color): string
    {
        $foreground = Branding::foreground($color);

        return "--primary:$color;--primary-foreground:$foreground;--sidebar-primary:$color;--sidebar-primary-foreground:$foreground;";
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['theme' => __('The appearance theme contains invalid or unsupported settings.')]);
    }
}

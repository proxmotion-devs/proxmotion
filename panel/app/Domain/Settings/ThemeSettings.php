<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Models\User;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\ValidationException;

/**
 * What a theme lets each administrator adjust for themself (docs/adr/0113).
 * The build writes the definitions of the theme and its parents, merged, into
 * its theme.json; a package carries them signed. Only values of their declared
 * type ever reach a page or its CSS.
 *
 * @phpstan-type Definition array{key: string, type: string, label: mixed, description?: mixed, group?: mixed, default: string|int|float|bool|null, options?: list<array{value: string, label: mixed}>, min?: int|float, max?: int|float, step?: int|float, unit?: string, maxLength?: int, cssVar?: string}
 */
final class ThemeSettings
{
    private const int MAX = 40;

    private const array FIELDS = ['key', 'type', 'label', 'description', 'group', 'default', 'options', 'min', 'max', 'step', 'unit', 'maxLength', 'cssVar'];

    private const array UNITS = ['', 'px', 'rem', 'em', '%', 'vw', 'ms', 's'];

    /** The settings are kept per theme, not per version of its package. */
    public static function owner(string $key): string
    {
        return explode('@', $key, 2)[0];
    }

    /**
     * The definitions, or none at all when any of them is malformed.
     *
     * @return list<Definition>
     */
    public static function definitions(mixed $raw): array
    {
        return self::valid($raw) ? $raw : [];
    }

    /** @phpstan-assert-if-true list<Definition> $raw */
    public static function valid(mixed $raw): bool
    {
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > self::MAX) {
            return false;
        }
        $keys = [];
        foreach ($raw as $item) {
            if (! is_array($item) || ! self::validDefinition($item) || isset($keys[$item['key']])) {
                return false;
            }
            $keys[$item['key']] = true;
        }

        return true;
    }

    /** @param array<array-key, mixed> $item */
    private static function validDefinition(array $item): bool
    {
        $type = $item['type'] ?? null;
        if (array_diff(array_keys($item), self::FIELDS)
            || ! is_string($item['key'] ?? null) || ! preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $item['key'])
            || ! self::validText($item['label'] ?? null)
            || (isset($item['description']) && ! self::validText($item['description']))
            || (isset($item['group']) && ! self::validText($item['group']))
            || ! array_key_exists('default', $item)) {
            return false;
        }
        if (isset($item['cssVar']) && ($type === 'text' || ! is_string($item['cssVar']) || ! preg_match('/\A--[a-z][a-z0-9-]{0,62}\z/', $item['cssVar']))) {
            return false;
        }

        $fits = match ($type) {
            'select', 'segmented' => self::validOptions($item['options'] ?? null),
            'number', 'range' => self::validRange($item, $type === 'range'),
            'text' => is_int($item['maxLength'] ?? 200) && ($item['maxLength'] ?? 200) >= 1 && ($item['maxLength'] ?? 200) <= 200,
            'boolean', 'color' => true,
            default => false,
        };

        // A colour may leave the default to the theme's own stylesheet.
        return $fits && (($type === 'color' && $item['default'] === null) || self::accepts($item, $item['default']));
    }

    private static function validText(mixed $text): bool
    {
        foreach (is_array($text) ? [...$text, $text['en'] ?? null] : [$text] as $value) {
            if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 300) {
                return false;
            }
        }

        return true;
    }

    private static function validOptions(mixed $options): bool
    {
        if (! is_array($options) || ! array_is_list($options) || count($options) < 2 || count($options) > 20) {
            return false;
        }
        foreach ($options as $option) {
            // No character that could end a CSS declaration or call a function.
            if (! is_array($option) || ! is_string($option['value'] ?? null) || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ,._%-]{0,63}\z/', $option['value']) || ! self::validText($option['label'] ?? null)) {
                return false;
            }
        }

        return count(array_unique(array_column($options, 'value'))) === count($options);
    }

    /** @param array<array-key, mixed> $item */
    private static function validRange(array $item, bool $bounded): bool
    {
        foreach (['min', 'max', 'step'] as $field) {
            if (isset($item[$field]) && (! self::isNumber($item[$field]) || abs($item[$field]) > 1_000_000)) {
                return false;
            }
        }

        return (! $bounded || isset($item['min'], $item['max']))
            && (! isset($item['min'], $item['max']) || $item['min'] < $item['max'])
            && (! isset($item['step']) || $item['step'] > 0)
            && in_array($item['unit'] ?? '', self::UNITS, true);
    }

    /** @phpstan-assert-if-true int|float $value */
    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    /** @param array<array-key, mixed> $item */
    private static function accepts(array $item, mixed $value): bool
    {
        return match ($item['type']) {
            'boolean' => is_bool($value),
            'color' => is_string($value) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $value) === 1,
            'select', 'segmented' => is_string($value) && in_array($value, array_column($item['options'], 'value'), true),
            'number', 'range' => self::isNumber($value) && abs($value) <= 1_000_000
                && $value >= ($item['min'] ?? $value) && $value <= ($item['max'] ?? $value),
            'text' => is_string($value) && mb_strlen($value) <= ($item['maxLength'] ?? 200) && preg_match('/[[:cntrl:]]/', $value) === 0,
            default => false,
        };
    }

    /**
     * What the user saved and the theme still accepts; anything else follows
     * the theme's default, also after an update changed a setting.
     *
     * @param  list<Definition>  $definitions
     * @return array<string, string|int|float|bool>
     */
    public static function saved(array $definitions, string $key, ?User $user): array
    {
        $all = $user?->theme_settings;
        $own = is_array($all) ? ($all[self::owner($key)] ?? null) : null;
        $saved = [];
        foreach (is_array($own) ? $definitions : [] as $item) {
            $value = $own[$item['key']] ?? null;
            if ($value !== null && self::accepts($item, $value)) {
                $saved[$item['key']] = $value;
            }
        }

        return $saved;
    }

    /**
     * @param  list<Definition>  $definitions
     * @param  array<string, string|int|float|bool>  $saved
     * @return array<string, string|int|float|bool|null>
     */
    public static function values(array $definitions, array $saved): array
    {
        return [...array_column($definitions, 'default', 'key'), ...$saved];
    }

    /**
     * The custom properties of what the user changed. Defaults stay with the
     * theme's stylesheet, so they never cover an appearance package.
     *
     * @param  list<Definition>  $definitions
     * @param  array<string, string|int|float|bool>  $saved
     */
    public static function css(array $definitions, array $saved): string
    {
        $rules = '';
        foreach ($definitions as $item) {
            $value = $saved[$item['key']] ?? null;
            if ($value === null || ! isset($item['cssVar'])) {
                continue;
            }
            $text = match (true) {
                is_bool($value) => $value ? '1' : '0',
                is_string($value) => $value,
                default => rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.').($item['unit'] ?? ''),
            };
            $rules .= $item['cssVar'].':'.$text.';';
        }

        return $rules === '' ? '' : 'html:root,html.dark{'.$rules.'}';
    }

    /**
     * The values of a form that differ from the theme's defaults.
     *
     * @param  list<Definition>  $definitions
     * @param  array<array-key, mixed>  $values
     * @return array<string, string|int|float|bool>
     */
    public static function validate(array $definitions, array $values): array
    {
        $errors = [];
        $changed = [];
        foreach ($definitions as $item) {
            $value = $values[$item['key']] ?? $item['default'];
            if ($value === null) {
                continue;
            }
            // Laravel turns an empty text into null, which means the default here.
            if (! self::accepts($item, $value)) {
                $errors['values.'.$item['key']] = __('This value is not allowed.');
            } elseif (! self::same($value, $item['default'])) {
                $changed[$item['key']] = $value;
            }
        }
        if ($errors !== [] || array_diff(array_keys($values), array_column($definitions, 'key'))) {
            throw ValidationException::withMessages($errors !== [] ? $errors : ['values' => __('The theme changed meanwhile. Reload the page.')]);
        }

        return $changed;
    }

    /** JSON turns 1.0 into 1, so numbers compare by value and everything else exactly. */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::isNumber($a) && self::isNumber($b) ? (float) $a === (float) $b : $a === $b;
    }

    /**
     * The form of Settings > Appearance, its texts in the reader's language.
     *
     * @param  list<Definition>  $definitions
     * @return list<array<string, mixed>>
     */
    public static function form(array $definitions): array
    {
        return array_map(static fn (array $item): array => [
            'key' => $item['key'],
            'type' => $item['type'],
            'label' => self::text($item['label']),
            'description' => self::text($item['description'] ?? null),
            'group' => self::text($item['group'] ?? null),
            'default' => $item['default'],
            'options' => array_map(static fn (array $option): array => ['value' => $option['value'], 'label' => self::text($option['label'])], $item['options'] ?? []),
            'min' => $item['min'] ?? null,
            'max' => $item['max'] ?? null,
            'step' => $item['step'] ?? null,
            'unit' => $item['unit'] ?? '',
            'maxLength' => $item['maxLength'] ?? 200,
        ], $definitions);
    }

    /** One text is a key of the panel's own translations; packages may bring theirs per language. */
    private static function text(mixed $text): ?string
    {
        if (is_array($text)) {
            $text = $text[App::getLocale()] ?? $text['en'];

            return is_string($text) ? $text : null;
        }
        if (! is_string($text)) {
            return null;
        }
        $translated = __($text);

        return is_string($translated) ? $translated : $text;
    }
}

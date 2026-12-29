<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

/** What was entered for a device, read with the settings its extension has now. */
final readonly class DeviceSettings
{
    /**
     * @param  array<string, string|int|float|bool|null>  $values
     * @param  list<string>  $missing  required settings without a usable value
     */
    private function __construct(public array $values, public array $missing) {}

    /** @param array<string, mixed> $saved */
    public static function of(ExtensionManifest $manifest, array $saved): self
    {
        $values = $missing = [];
        foreach ($manifest->settings as $field) {
            $value = $saved[$field['key']] ?? null;
            // An update may have changed the type or the options.
            $fits = match ($field['type']) {
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'select' => in_array($value, $field['options'], true),
                default => is_string($value) && $value !== '',
            };
            $values[$field['key']] = $fits ? $value : $field['default'];
            if ($field['required'] && $values[$field['key']] === null) {
                $missing[] = $field['key'];
            }
        }

        return new self($values, $missing);
    }
}

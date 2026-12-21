<?php

declare(strict_types=1);

namespace App\Console\Commands\PanelBackups;

/**
 * Turns a stored panel backup error (an English key and its placeholders)
 * into the English text for the console.
 */
trait DescribesErrors
{
    private function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * @param  array{key?: string, replace?: array<string, string|int>}|null  $error
     */
    private function describe(?array $error): string
    {
        if ($error === null) {
            return 'Unknown error.';
        }

        $pairs = [];

        foreach ($error['replace'] ?? [] as $name => $value) {
            $pairs[':'.$name] = (string) $value;
        }

        return strtr($error['key'] ?? 'Unknown error.', $pairs);
    }
}

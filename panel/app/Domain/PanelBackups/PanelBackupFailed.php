<?php

declare(strict_types=1);

namespace App\Domain\PanelBackups;

use RuntimeException;

/**
 * A panel backup, verification or restore that cannot go on (docs/adr/0068).
 * $key is an English translation key with :placeholders filled from
 * $replace, so it can be stored and translated where it is shown; the
 * message is the filled-in English text.
 */
final class PanelBackupFailed extends RuntimeException
{
    /** @param array<string, string|int> $replace */
    public function __construct(public readonly string $key, public readonly array $replace = [])
    {
        $pairs = [];

        foreach ($replace as $name => $value) {
            $pairs[':'.$name] = (string) $value;
        }

        parent::__construct(strtr($key, $pairs));
    }

    /**
     * What is stored as a backup's error: the key and its placeholders.
     *
     * @return array{key: string, replace: array<string, string>}
     */
    public function toError(): array
    {
        return ['key' => $this->key, 'replace' => array_map(strval(...), $this->replace)];
    }
}

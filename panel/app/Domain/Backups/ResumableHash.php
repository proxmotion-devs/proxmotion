<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use HashContext;
use RuntimeException;

/**
 * A SHA-256 that goes on in the next job. PHP offers no other way to save an
 * unfinished one than serializing its context. The only `unserialize()` of the
 * panel (SecurityInvariantsTest): it makes nothing but a HashContext, and its
 * input comes only from the encrypted, authenticated checkpoint of an export.
 */
final class ResumableHash
{
    public static function save(HashContext $hash): string
    {
        return base64_encode(serialize($hash));
    }

    public static function load(?string $state): HashContext
    {
        if ($state === null) {
            return hash_init('sha256');
        }

        $hash = unserialize((string) base64_decode($state, true), ['allowed_classes' => [HashContext::class]]);

        return $hash instanceof HashContext ? $hash : throw new RuntimeException;
    }
}

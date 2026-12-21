<?php

declare(strict_types=1);

namespace App\Domain\PanelBackups;

use Illuminate\Encryption\Encrypter;

/**
 * The two keys a panel backup depends on (docs/adr/0068 §2): the backup key
 * that encrypts archives (PROXMOTION_BACKUP_KEY) and APP_KEY, which encrypts
 * columns inside them. Neither is ever returned, logged or stored; APP_KEY
 * only as an HMAC fingerprint that reveals nothing about it.
 */
final class BackupKeys
{
    private const string FINGERPRINT_LABEL = 'proxmotion backup app-key fingerprint';

    public static function configured(): bool
    {
        return self::decode(config('proxmotion.panel_backups.key')) !== null;
    }

    public static function cipher(): BackupCipher
    {
        $key = self::decode(config('proxmotion.panel_backups.key'));

        if ($key === null) {
            throw new PanelBackupFailed(blank(config('proxmotion.panel_backups.key'))
                ? 'No backup key is set: add PROXMOTION_BACKUP_KEY to .env (see the panel backups guide).'
                : 'PROXMOTION_BACKUP_KEY must be "base64:" followed by 32 random bytes.');
        }

        return new BackupCipher($key);
    }

    /**
     * A new key in the form .env takes; for the installer, never printed.
     */
    public static function generate(): string
    {
        return 'base64:'.base64_encode(Encrypter::generateKey('aes-256-gcm'));
    }

    public static function appKeyFingerprint(): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        return hash_hmac('sha256', self::FINGERPRINT_LABEL, $key);
    }

    private static function decode(mixed $value): ?string
    {
        if (! is_string($value) || ! str_starts_with($value, 'base64:')) {
            return null;
        }

        $key = base64_decode(substr($value, 7), true);

        return is_string($key) && strlen($key) === 32 ? $key : null;
    }
}

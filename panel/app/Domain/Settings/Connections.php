<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\PanelBackups\PanelBackupStore;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use JsonException;
use SensitiveParameter;

/**
 * Servers the panel itself signs in to: the mail server, the remote targets
 * of its own backups (docs/adr/0081) and the chats that get its notifications
 * (docs/adr/0082). Saved by Owners on Panel settings and encrypted as a
 * whole; what was never saved comes from .env, chats aside.
 */
final class Connections
{
    /** Chats: set up in the panel only, never in .env (docs/adr/0082). */
    public const array CHATS = ['telegram', 'discord', 'webhook'];

    /** What has no values in .env. */
    public const array PANEL_ONLY = [...self::CHATS, 'smb', 'google'];

    /** Every field of a connection. */
    public const array FIELDS = [
        'mail' => ['mailer', 'host', 'port', 'encryption', 'username', 'password', 'from_address', 'from_name'],
        's3' => ['endpoint', 'region', 'bucket', 'prefix', 'key', 'secret', 'path_style'],
        'sftp' => ['host', 'port', 'username', 'password', 'private_key', 'root', 'host_fingerprint'],
        // A Windows or Samba share (docs/adr/0084).
        'smb' => ['host', 'share', 'base', 'domain', 'username', 'password'],
        // Signed in with a code (docs/adr/0083); a customer's copies may use the account too.
        'google' => ['client_id', 'client_secret', 'refresh_token', 'account_id', 'account_email'],
        'telegram' => ['bot_token', 'chat_id', 'thread_id', 'locale', 'events', 'activity'],
        'discord' => ['webhook_url', 'locale', 'events', 'activity'],
        // Any receiver of the provider's own (docs/adr/0096 §6).
        'webhook' => ['url', 'signing_secret', 'locale', 'events', 'activity'],
    ];

    /** Fields never shown again once saved. */
    public const array SECRETS = [
        'mail' => ['password'],
        's3' => ['secret'],
        'sftp' => ['password', 'private_key'],
        'smb' => ['password'],
        'google' => ['client_secret', 'refresh_token'],
        'telegram' => ['bot_token'],
        // Whoever has the address can post to the channel.
        'discord' => ['webhook_url'],
        // Such addresses often hold a token. A new address asks for the signing secret again.
        'webhook' => ['url', 'signing_secret'],
    ];

    /** Fields that say where a secret is sent: with a new one, the secret has to be entered again. */
    public const array DESTINATIONS = [
        'mail' => ['host', 'port', 'encryption', 'username'],
        's3' => ['endpoint', 'bucket', 'key'],
        'sftp' => ['host', 'port', 'username', 'host_fingerprint'],
        'smb' => ['host', 'domain', 'username'],
        'google' => ['client_id'],
        // Their secrets only ever go to Telegram and Discord.
        'telegram' => [],
        'discord' => [],
        'webhook' => [],
    ];

    /**
     * What was saved in the panel, secrets included; null when nothing was,
     * or when it cannot be read any more (a restore with another APP_KEY).
     *
     * @return array<string, mixed>|null
     */
    public static function saved(string $name): ?array
    {
        $stored = PanelSettings::connection($name);

        if ($stored === null) {
            return null;
        }

        try {
            $values = json_decode(Crypt::decryptString($stored), true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            Log::warning("The saved {$name} connection cannot be decrypted; the values of .env are used.");

            return null;
        }

        return is_array($values) ? $values : null;
    }

    /**
     * The values in use, from the panel or else .env, without secrets.
     *
     * @return array<string, mixed>
     */
    public static function shown(string $name): array
    {
        $values = self::saved($name) ?? self::fromEnvironment($name);

        return array_diff_key(array_intersect_key($values, array_flip(self::FIELDS[$name])), array_flip(self::SECRETS[$name]));
    }

    /**
     * Which secrets are saved in the panel.
     *
     * @return list<string>
     */
    public static function storedSecrets(string $name): array
    {
        $saved = self::saved($name) ?? [];

        return array_values(array_filter(self::SECRETS[$name], static fn (string $field): bool => filled($saved[$field] ?? null)));
    }

    /**
     * Where the values in use come from.
     *
     * @return 'panel'|'env'|'unreadable'|'none'
     */
    public static function source(string $name): string
    {
        if (PanelSettings::connection($name) === null) {
            return in_array($name, self::PANEL_ONLY, true) ? 'none' : 'env';
        }

        return self::saved($name) === null ? 'unreadable' : 'panel';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function save(string $name, #[SensitiveParameter] array $values): void
    {
        $values = array_intersect_key($values, array_flip(self::FIELDS[$name]));

        PanelSettings::saveConnection($name, Crypt::encryptString(json_encode($values, JSON_THROW_ON_ERROR)));
    }

    /** Back to the values of .env; a chat is no longer used. */
    public static function forget(string $name): void
    {
        PanelSettings::saveConnection($name, null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fromEnvironment(string $name): array
    {
        if (in_array($name, self::PANEL_ONLY, true)) {
            return [];
        }

        if (in_array($name, PanelBackupStore::TARGETS, true)) {
            $values = config("proxmotion.panel_backups.{$name}");

            return is_array($values) ? $values : [];
        }

        return PanelMail::fromEnvironment();
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Settings administrators change on the Panel settings page (docs/adr/0038).
 * A setting never saved there keeps the value of config/proxmotion.php, i.e.
 * its .env variable or default. Security and deployment settings (2FA, the
 * console proxy) stay in .env only.
 *
 * Saved values are cached until the next save, so queue workers and the
 * scheduler see a change without a restart.
 */
final class PanelSettings
{
    public const array BACKUP_EMAIL = ['panel_backup_email', 'panel_backup_email_max_mb'];

    /** Settings that ask for the password again when they change. */
    public const array CONFIRMED = [...self::BACKUP_EMAIL, 'panel_networks'];

    public const array CONSOLE_KEYBOARDS = ['us', 'gb', 'tr-q', 'tr-f', 'de', 'fr'];

    /** Whose clock the panel trusts and how long someone stays signed in: only Owners change these (docs/adr/0081). */
    public const array OWNERS_ONLY = ['internet_time', 'time_sources', 'session_lifetime_minutes'];

    /**
     * Each setting and the config/proxmotion.php key it overrides.
     */
    public const array KEYS = [
        'suspend_mode' => 'power.suspend_mode',
        'shutdown_timeout_seconds' => 'power.shutdown_timeout_seconds',
        'cross_cluster_moves' => 'moves.cross_cluster',
        'move_deadline_minutes' => 'moves.deadline_minutes',
        'move_bwlimit_kib' => 'moves.bwlimit_kib',
        'min_vmid' => 'provisioning.min_vmid',
        'terminated_listed_days' => 'provisioning.terminated_listed_days',
        'provisioning_deadline_minutes' => 'provisioning.deadline_minutes',
        'backup_deadline_minutes' => 'backups.deadline_minutes',
        'backup_window_start' => 'backups.window_start',
        'backup_window_end' => 'backups.window_end',
        'backups_per_node' => 'backups.per_node',
        'backups_per_storage' => 'backups.per_storage',
        'backup_downloads' => 'backups.downloads',
        'download_url' => 'backups.download_url',
        'backups_keep_terminated_days' => 'backups.keep_terminated_days',
        'verify_dns_name' => 'provisioning.verify_dns_name',
        'panel_networks' => 'panel_networks',
        'session_lifetime_minutes' => 'session_lifetime_minutes',
        'update_checks' => 'update_checks',
        'internet_time' => 'time.internet',
        'time_sources' => 'time.sources',
        'protected_networks' => 'protected_networks',
        'drift_stopped_grace_minutes' => 'drift.stopped_grace_minutes',
        'timezone' => 'time.zone',
        'audit_retention_days' => 'audit.retention_days',
        'error_sample_retention_days' => 'errors.sample_retention_days',
        'error_retention_days' => 'errors.retention_days',
        'storage_warning_percent' => 'storage.warning_percent',
        'component_checks' => 'monitoring.component_checks',
        'dashboard_refresh_seconds' => 'monitoring.refresh_seconds',
        'alert_iowait_percent' => 'monitoring.iowait_percent',
        'alert_memory_percent' => 'monitoring.memory_percent',
        'alert_ip_pool_percent' => 'monitoring.ip_pool_percent',
        'alert_forecast_days' => 'monitoring.forecast_days',
        'disk_read_minutes' => 'monitoring.disk_read_minutes',
        'disk_life_warning_percent' => 'monitoring.disk_life_warning_percent',
        'disk_life_critical_percent' => 'monitoring.disk_life_critical_percent',
        'disk_temperature_warning' => 'monitoring.disk_temperature_warning',
        'disk_temperature_critical' => 'monitoring.disk_temperature_critical',
        'storage_critical_percent' => 'storage.critical_percent',
        'console_max_minutes' => 'console.max_minutes',
        'console_idle_minutes' => 'console.idle_minutes',
        'console_keyboard' => 'console.keyboard',
        'docs_url' => 'docs_url',
        'traffic_reset_day' => 'usage.traffic_reset_day',
        'traffic_counted' => 'usage.traffic_counted',
        'traffic_action' => 'usage.traffic_action',
        'traffic_throttle_mbps' => 'usage.traffic_throttle_mbps',
        'usage_cpu_percent' => 'usage.cpu_percent',
        'usage_memory_percent' => 'usage.memory_percent',
        'usage_disk_mb_s' => 'usage.disk_mb_s',
        'usage_network_mbps' => 'usage.network_mbps',
        'usage_window_minutes' => 'usage.window_minutes',
        'usage_action' => 'usage.action',
        'password_length' => 'passwords.length',
        'password_characters' => 'passwords.characters',
        'password_prefix' => 'passwords.prefix',
        'password_suffix' => 'passwords.suffix',
        'ssh_keys_max' => 'ssh_keys.max',
        'notifications_enabled' => 'notifications.enabled',
        'notification_recipients' => 'notifications.recipients',
        'notification_throttle_minutes' => 'notifications.throttle_minutes',
        'notification_reminder_hours' => 'notifications.reminder_hours',
        'brand_name' => 'branding.name',
        'brand_color' => 'branding.color',
        'support_email' => 'branding.support_email',
        'support_url' => 'branding.support_url',
        'brand_logo' => 'branding.logo',
        'brand_logo_dark' => 'branding.logo_dark',
        'brand_favicon' => 'branding.favicon',
        'panel_backup_schedule' => 'panel_backups.schedule',
        'panel_backup_time' => 'panel_backups.time',
        'panel_backup_keep' => 'panel_backups.keep',
        'panel_backup_targets' => 'panel_backups.targets',
        'panel_backup_email' => 'panel_backups.email',
        'panel_backup_email_max_mb' => 'panel_backups.email_max_mb',
    ];

    /**
     * Settings saved by uploading a file on the Branding page, not with its
     * form: the file names of Branding::IMAGES (docs/adr/0053).
     */
    public const array UPLOADS = ['brand_logo', 'brand_logo_dark', 'brand_favicon'];

    /**
     * The pages of Panel settings, listed under it in the menu, and the
     * settings each one saves (resources/js/lib/settingsCategories.ts).
     */
    public const array CATEGORIES = [
        'general' => ['timezone', 'internet_time', 'time_sources', 'update_checks', 'console_max_minutes', 'console_idle_minutes', 'console_keyboard', 'drift_stopped_grace_minutes', 'storage_warning_percent', 'storage_critical_percent', 'docs_url', 'audit_retention_days', 'error_sample_retention_days', 'error_retention_days'],
        'branding' => ['brand_name', 'brand_color', 'support_email', 'support_url'],
        'security' => ['panel_networks', 'session_lifetime_minutes', 'protected_networks'],
        'servers' => [
            'suspend_mode',
            'shutdown_timeout_seconds',
            'min_vmid',
            'provisioning_deadline_minutes',
            'verify_dns_name',
            'password_length',
            'password_characters',
            'password_prefix',
            'password_suffix',
            'ssh_keys_max',
            'cross_cluster_moves',
            'move_deadline_minutes',
            'move_bwlimit_kib',
            'terminated_listed_days',
        ],
        'usage' => [
            'traffic_reset_day',
            'traffic_counted',
            'traffic_action',
            'traffic_throttle_mbps',
            'usage_cpu_percent',
            'usage_memory_percent',
            'usage_disk_mb_s',
            'usage_network_mbps',
            'usage_window_minutes',
            'usage_action',
        ],
        'backups' => [
            'backup_window_start',
            'backup_window_end',
            'backups_per_node',
            'backups_per_storage',
            'backup_downloads',
            'download_url',
            'backup_deadline_minutes',
            'backups_keep_terminated_days',
            'panel_backup_schedule',
            'panel_backup_time',
            'panel_backup_keep',
            'panel_backup_targets',
            ...self::BACKUP_EMAIL,
        ],
        'monitoring' => ['component_checks', 'dashboard_refresh_seconds', 'alert_iowait_percent', 'alert_memory_percent', 'alert_ip_pool_percent', 'alert_forecast_days', 'disk_read_minutes', 'disk_life_warning_percent', 'disk_life_critical_percent', 'disk_temperature_warning', 'disk_temperature_critical'],
        'notifications' => ['notifications_enabled', 'notification_recipients', 'notification_throttle_minutes', 'notification_reminder_hours'],
    ];

    /** Pages of 1.0.7 and older, and the one that has their settings now. */
    public const array MOVED = ['network' => 'security', 'environment' => 'security', 'panel_backups' => 'backups'];

    private const string CACHE_KEY = 'panel-settings';

    /** @return array<string, mixed> */
    public static function maintenance(): array
    {
        return self::saved()[CustomerMaintenance::KEY] ?? [];
    }

    /** A connection of the panel as saved, still encrypted (docs/adr/0081). */
    public static function connection(string $name): ?string
    {
        $value = self::saved()['connection_'.$name] ?? null;

        return is_string($value) ? $value : null;
    }

    public static function saveConnection(string $name, ?string $encrypted): void
    {
        if ($encrypted === null) {
            DB::table('settings')->where('key', 'connection_'.$name)->delete();
        } else {
            DB::table('settings')->updateOrInsert(['key' => 'connection_'.$name], ['value' => json_encode($encrypted, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        }

        Cache::forget(self::CACHE_KEY);
    }

    public static function theme(): string
    {
        $value = self::saved()['theme'] ?? config('proxmotion.theme');

        return is_string($value) ? $value : 'default';
    }

    public static function selectTheme(string $key): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'theme'], ['value' => json_encode($key, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        Cache::forget(self::CACHE_KEY);
    }

    /** @return array<string, array{key: string, enabled: bool}> */
    public static function themePublishers(): array
    {
        return self::saved()['theme_publishers'] ?? [];
    }

    // The theme management lock serializes updates to this setting.
    public static function saveThemePublisher(string $publisher, string $key, bool $enabled): void
    {
        $publishers = self::themePublishers();
        $publishers[$publisher] = ['key' => $key, 'enabled' => $enabled];
        DB::table('settings')->updateOrInsert(['key' => 'theme_publishers'], [
            'value' => json_encode($publishers, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);
        self::flush();
    }

    /**
     * Forget the cached values, e.g. after a restore replaced the table.
     */
    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * The saved value, else the one from config/proxmotion.php.
     */
    public static function get(string $key): mixed
    {
        $config = self::KEYS[$key] ?? throw new InvalidArgumentException("Unknown panel setting {$key}.");
        $saved = self::saved();

        return array_key_exists($key, $saved) ? $saved[$key] : config("proxmotion.{$config}");
    }

    /**
     * Every setting with the value in use.
     *
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $values = [];

        foreach (array_keys(self::KEYS) as $key) {
            $values[$key] = self::get($key);
        }

        return $values;
    }

    /**
     * The settings never saved on the page, which still follow .env.
     *
     * @return list<string>
     */
    public static function unsaved(): array
    {
        return array_values(array_diff(array_keys(self::KEYS), array_keys(self::saved())));
    }

    /**
     * Save the given settings and return what changed, as [key => [from, to]].
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function save(array $values): array
    {
        $changes = [];
        $now = now();

        DB::transaction(function () use ($values, $now, &$changes) {
            foreach ($values as $key => $value) {
                if (! array_key_exists($key, self::KEYS)) {
                    throw new InvalidArgumentException("Unknown panel setting {$key}.");
                }

                $current = self::get($key);

                if ($current !== $value) {
                    $changes[$key] = ['from' => $current, 'to' => $value];
                }

                DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_at' => $now]);
            }
        });

        Cache::forget(self::CACHE_KEY);

        return $changes;
    }

    /**
     * @return array<string, mixed>
     */
    private static function saved(): array
    {
        /** @var array<string, mixed> */
        return Cache::rememberForever(self::CACHE_KEY, fn () => DB::table('settings')->pluck('value', 'key')
            ->map(fn (mixed $value) => json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR))
            ->all());
    }
}

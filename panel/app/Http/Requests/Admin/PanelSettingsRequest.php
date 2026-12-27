<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Access\PanelNetworks;
use App\Domain\PanelBackups\PanelBackups;
use App\Domain\PanelBackups\PanelBackupStore;
use App\Domain\Servers\PasswordGenerator;
use App\Domain\Servers\ServerSshKeys;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Enums\SuspendMode;
use App\Http\Middleware\DownloadAddress;
use App\Rules\Hostname;
use App\Rules\NetworkList;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * One page of Panel settings (docs/adr/0038): every setting of its category
 * (PanelSettings::CATEGORIES) is sent and saved; empty optional fields arrive
 * as null.
 */
class PanelSettingsRequest extends FormRequest
{
    /** Further notification recipients besides the administrators (docs/adr/0044). */
    private const int MAX_RECIPIENTS = 10;

    /** The shortest backup window (docs/adr/0051 §6), three runs of backups:schedule. */
    private const int MIN_BACKUP_WINDOW_MINUTES = 30;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $owner = $this->user()?->isOwner() === true;

        return array_intersect_key([
            'suspend_mode' => ['required', Rule::enum(SuspendMode::class)],
            'shutdown_timeout_seconds' => ['required', 'integer', 'min:10', 'max:3600'],
            'cross_cluster_moves' => ['required', 'boolean'],
            'move_deadline_minutes' => ['required', 'integer', 'min:30', 'max:10080'],
            'move_bwlimit_kib' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'terminated_listed_days' => ['required', 'integer', 'min:0', 'max:3650'],
            // 0: from Proxmox's next free ID; Proxmox's VMIDs start at 100.
            'min_vmid' => ['bail', 'required', 'integer', 'min:0', 'max:999999999', function (string $attribute, mixed $value, Closure $fail) {
                if ((int) $value > 0 && (int) $value < 100) {
                    $fail(__('Enter 0 or a VMID of at least 100.'));
                }
            }],
            'provisioning_deadline_minutes' => ['required', 'integer', 'min:15', 'max:1440'],
            'backup_deadline_minutes' => ['required', 'integer', 'min:30', 'max:2880'],
            // Scheduled backups (docs/adr/0051 §6); a window may end on the next day, but not where it starts.
            'backup_window_start' => ['required', 'string', 'date_format:H:i'],
            // backups:schedule runs every 10 minutes: a shorter window could fall between two runs.
            'backup_window_end' => ['required', 'string', 'date_format:H:i', function (string $attribute, mixed $value, Closure $fail) {
                $start = $this->input('backup_window_start');

                // A malformed time already fails date_format.
                if (! is_string($start) || ! is_string($value) || preg_match('/^\d{2}:\d{2}$/', $start) !== 1 || preg_match('/^\d{2}:\d{2}$/', $value) !== 1) {
                    return;
                }

                $minutes = fn (string $time): int => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);

                if (($minutes($value) - $minutes($start) + 1440) % 1440 < self::MIN_BACKUP_WINDOW_MINUTES) {
                    $fail(__('The backup window must be at least :minutes minutes long.', ['minutes' => self::MIN_BACKUP_WINDOW_MINUTES]));
                }
            }],
            'backups_per_node' => ['required', 'integer', 'min:1', 'max:20'],
            'backups_per_storage' => ['required', 'integer', 'min:1', 'max:50'],
            'backup_downloads' => ['required', 'integer', 'min:1', 'max:50'],
            // Another name than the panel's: nothing else is served there (docs/adr/0086).
            'download_url' => ['nullable', 'string', 'max:255', str_starts_with((string) config('app.url'), 'https://') ? 'url:https' : 'url:http,https', 'regex:~\Ahttps?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?/?\z~', function (string $attribute, mixed $value, Closure $fail) {
                // Nor the name this page was opened under, where APP_URL says another.
                if (in_array(DownloadAddress::host($value), [DownloadAddress::host(config('app.url')), DownloadAddress::name($this->getHost())], true)) {
                    $fail(__('Use another host name than the panel has. Nothing else is served there.'));
                }
            }],
            'backups_keep_terminated_days' => ['required', 'integer', 'min:0', 'max:365'],
            'verify_dns_name' => ['nullable', 'string', 'max:253', new Hostname],
            // Where the panel may be opened from (docs/adr/0080).
            'panel_networks' => ['nullable', 'string', 'max:4000', new NetworkList],
            // Others send these three unchanged; withValidator() refuses anything else.
            'session_lifetime_minutes' => ! $owner ? ['nullable'] : ['required', 'integer', 'min:5', 'max:10080'],
            'update_checks' => ['required', 'boolean'],
            'internet_time' => ! $owner ? ['nullable'] : ['required', 'boolean'],
            // Two of them have to agree (docs/adr/0077). Switched off, the saved ones stay.
            'time_sources' => ! $owner || ! $this->boolean('internet_time') ? ['nullable', 'string', 'max:1000'] : ['required', 'string', 'max:1000', function (string $attribute, mixed $value, Closure $fail) {
                $sources = is_string($value) ? self::lines($value) : [];

                if (count($sources) < 2 || count($sources) > 5) {
                    $fail(__('Enter between 2 and 5 addresses.'));
                }

                foreach ($sources as $source) {
                    if (preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?\z~i', $source) !== 1) {
                        $fail(__('Enter addresses like https://www.example.com, one per line.'));

                        return;
                    }
                }
            }],
            'protected_networks' => ['nullable', 'string', 'max:4000', new NetworkList],
            'drift_stopped_grace_minutes' => ['required', 'integer', 'min:0', 'max:10080'],
            // What administrators read; the database keeps UTC (docs/adr/0077).
            'timezone' => ['required', 'string', 'timezone:all'],
            'audit_retention_days' => ['required', 'integer', 'min:30', 'max:3650'],
            'error_sample_retention_days' => ['required', 'integer', 'min:1', 'max:365'],
            'error_retention_days' => ['required', 'integer', 'min:7', 'max:730', 'gte:error_sample_retention_days'],
            // Storage health (docs/adr/0047).
            'storage_warning_percent' => ['required', 'integer', 'min:50', 'max:99'],
            'storage_critical_percent' => ['required', 'integer', 'min:51', 'max:100', 'gt:storage_warning_percent'],
            'console_max_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            // The dashboard's live figures (docs/adr/0059).
            'component_checks' => ['required', 'boolean'],
            'dashboard_refresh_seconds' => ['required', 'integer', 'min:10', 'max:300'],
            'alert_iowait_percent' => ['required', 'integer', 'min:5', 'max:100'],
            'alert_memory_percent' => ['required', 'integer', 'min:50', 'max:100'],
            'alert_ip_pool_percent' => ['required', 'integer', 'min:50', 'max:100'],
            'alert_forecast_days' => ['required', 'integer', 'min:0', 'max:365'],
            'disk_read_minutes' => ['required', 'integer', 'min:10', 'max:1440'],
            'disk_life_warning_percent' => ['required', 'integer', 'min:1', 'max:99'],
            'disk_life_critical_percent' => ['required', 'integer', 'min:0', 'max:98', 'lt:disk_life_warning_percent'],
            'disk_temperature_warning' => ['required', 'integer', 'min:30', 'max:99'],
            'disk_temperature_critical' => ['required', 'integer', 'min:31', 'max:120', 'gt:disk_temperature_warning'],
            'console_idle_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'console_keyboard' => ['required', 'string', Rule::in(PanelSettings::CONSOLE_KEYBOARDS)],
            'docs_url' => ['nullable', 'string', 'max:255', 'url:https'],
            // Traffic quotas and usage limits (docs/adr/0039); a limit left empty is off.
            'traffic_reset_day' => ['required', 'integer', 'min:1', 'max:28'],
            'traffic_counted' => ['required', 'string', 'in:both,out,in'],
            'traffic_action' => ['required', 'string', 'in:none,throttle,suspend'],
            // The speed over the quota of packages without their own (docs/adr/0087).
            'traffic_throttle_mbps' => ['required', 'integer', 'between:1,400000'],
            'usage_cpu_percent' => ['nullable', 'integer', 'min:1', 'max:100'],
            'usage_memory_percent' => ['nullable', 'integer', 'min:1', 'max:100'],
            'usage_disk_mb_s' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'usage_network_mbps' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'usage_window_minutes' => ['required', 'integer', 'min:15', 'max:1440'],
            'usage_action' => ['required', 'string', 'in:none,stop,suspend'],
            // Generated root passwords (docs/adr/0038). Affixes use only characters that survive copying and typing.
            'password_length' => ['required', 'integer', 'min:12', 'max:64'],
            'password_characters' => ['required', 'string', 'in:lower,mixed,symbols'],
            'password_prefix' => ['nullable', 'string', 'max:32', Rule::regex('/^[A-Za-z0-9!@#%+=.,:_-]+$/')],
            'password_suffix' => ['nullable', 'string', 'max:32', Rule::regex('/^[A-Za-z0-9!@#%+=.,:_-]+$/')],
            // SSH keys per server (docs/adr/0049 §12); servers keep what they have when it is lowered.
            'ssh_keys_max' => ['required', 'integer', 'min:1', 'max:'.ServerSshKeys::CEILING],
            // Email notifications (docs/adr/0044): recipients one per line or comma-separated.
            'notifications_enabled' => ['required', 'boolean'],
            'notification_recipients' => ['nullable', 'string', 'max:2550', function (string $attribute, mixed $value, Closure $fail) {
                if (! is_string($value)) {
                    return;
                }

                $addresses = self::addresses($value);

                if (count($addresses) > self::MAX_RECIPIENTS) {
                    $fail(__('Enter at most :count addresses.', ['count' => self::MAX_RECIPIENTS]));
                }

                foreach ($addresses as $address) {
                    if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                        $fail(__(':address is not a valid email address.', ['address' => $address]));

                        return;
                    }
                }
            }],
            'notification_throttle_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
            'notification_reminder_hours' => ['required', 'integer', 'min:0', 'max:720'],
            // Branding (docs/adr/0053); empty: APP_NAME, the default theme, no support contact.
            'brand_name' => ['nullable', 'string', 'max:60'],
            'brand_color' => ['nullable', 'string', Rule::regex('/^#[0-9a-fA-F]{6}$/')],
            'support_email' => ['nullable', 'string', 'max:255', 'email'],
            'support_url' => ['nullable', 'string', 'max:255', 'url:https'],
            // Backups of the panel itself (docs/adr/0068 §4); targets are configured in .env only.
            'panel_backup_schedule' => ['required', Rule::in(PanelBackups::SCHEDULES)],
            'panel_backup_time' => ['required', 'string', 'date_format:H:i'],
            'panel_backup_keep' => ['required', 'integer', 'min:1', 'max:365'],
            'panel_backup_targets' => ['present', 'array'],
            'panel_backup_email' => ['sometimes', 'nullable', 'string', 'email:filter', 'max:254'],
            'panel_backup_email_max_mb' => ['sometimes', 'required', 'integer', 'between:1,50'],
        ], array_flip($this->fields())) + (in_array('panel_backup_targets', $this->fields(), true)
            ? ['panel_backup_targets.*' => ['string', Rule::in(PanelBackupStore::TARGETS)]]
            : []);
    }

    /**
     * Email addresses entered one per line or comma-separated, lowercase, each once.
     *
     * @return list<string>
     */
    private static function addresses(string $value): array
    {
        $addresses = preg_split('/[\s,;]+/', strtolower($value), flags: PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique($addresses === false ? [] : $addresses));
    }

    /**
     * @return list<string>
     */
    private static function lines(string $value): array
    {
        $lines = preg_split('/[\s,]+/', $value, flags: PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique($lines === false ? [] : $lines));
    }

    /**
     * The settings of the page's category.
     *
     * @return list<string>
     */
    private function fields(): array
    {
        return PanelSettings::CATEGORIES[(string) $this->route('category')] ?? [];
    }

    /**
     * Windows refuses a password with fewer than three kinds of characters
     * (lowercase, uppercase, digits, symbols), so a format with fewer is refused
     * here too. The random part is checked by the generator's own alphabet.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $data = $validator->getData();

            // Only Owners shorten or lengthen the audit trail (docs/adr/0067 §5.6).
            if (array_key_exists('audit_retention_days', $data) && (int) $data['audit_retention_days'] !== (int) PanelSettings::get('audit_retention_days') && ! $this->user()?->isOwner()) {
                $validator->errors()->add('audit_retention_days', __('Only Owners may change how long the activity log is kept.'));
            }

            foreach ($this->user()?->isOwner() ? [] : PanelSettings::OWNERS_ONLY as $key) {
                $sent = $data[$key] ?? null;
                $same = match (true) {
                    ! array_key_exists($key, $data) => true,
                    $key === 'time_sources' => is_string($sent) && self::lines($sent) === PanelSettings::get($key),
                    $key === 'internet_time' => $this->boolean($key) === (bool) PanelSettings::get($key),
                    default => is_numeric($sent) && (int) $sent === (int) PanelSettings::get($key),
                };

                if (! $same) {
                    $validator->errors()->add($key, __('Only Owners may change this.'));
                }
            }

            // Who may lock others out, and never oneself (docs/adr/0080).
            if (array_key_exists('panel_networks', $data) && ! $validator->errors()->has('panel_networks')) {
                $networks = NetworkList::canonical(is_string($data['panel_networks']) ? $data['panel_networks'] : null);

                if ($networks !== PanelNetworks::list() && ! $this->user()?->isOwner()) {
                    $validator->errors()->add('panel_networks', __('Only Owners may change where the panel can be opened from.'));
                } elseif ($networks !== [] && ! PanelNetworks::contains($networks, $this->ip())) {
                    $validator->errors()->add('panel_networks', __('Your own address (:address) is not in the list, so you would lock yourself out.', ['address' => (string) $this->ip()]));
                }
            }

            // What is deleted concerns every resource (docs/adr/0073 §5).
            foreach (['error_sample_retention_days', 'error_retention_days'] as $key) {
                if (array_key_exists($key, $data) && (int) $data[$key] !== (int) PanelSettings::get($key) && $this->user()?->hasUnrestrictedScope() !== true) {
                    $validator->errors()->add($key, __('Only administrators who see every resource may change how long errors are kept.'));
                }
            }
        });

        $validator->after(function (Validator $validator): void {
            if (! in_array('password_characters', $this->fields(), true) || $validator->errors()->hasAny(['password_characters', 'password_prefix', 'password_suffix'])) {
                return;
            }

            $data = $validator->getData();

            if (PasswordGenerator::kinds((string) $data['password_characters'], (string) ($data['password_prefix'] ?? ''), (string) ($data['password_suffix'] ?? '')) < 3) {
                $validator->errors()->add('password_characters', __('Windows requires at least three kinds of characters (lowercase, uppercase, digits, symbols). Choose more characters, or add a symbol or capital letter to the prefix or suffix.'));
            }
        });
    }

    /**
     * The settings with the types PanelSettings stores.
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $data = $this->validated();
        $optionalInt = fn (string $key): ?int => isset($data[$key]) ? (int) $data[$key] : null;
        $optionalString = fn (string $key): ?string => isset($data[$key]) && trim((string) $data[$key]) !== '' ? trim((string) $data[$key]) : null;

        $values = [
            'suspend_mode' => fn () => (string) $data['suspend_mode'],
            'shutdown_timeout_seconds' => fn () => (int) $data['shutdown_timeout_seconds'],
            'cross_cluster_moves' => fn () => (bool) $data['cross_cluster_moves'],
            'move_deadline_minutes' => fn () => (int) $data['move_deadline_minutes'],
            'move_bwlimit_kib' => fn () => $optionalInt('move_bwlimit_kib'),
            'terminated_listed_days' => fn () => (int) $data['terminated_listed_days'],
            'min_vmid' => fn () => (int) $data['min_vmid'],
            'provisioning_deadline_minutes' => fn () => (int) $data['provisioning_deadline_minutes'],
            'backup_deadline_minutes' => fn () => (int) $data['backup_deadline_minutes'],
            'backup_window_start' => fn () => (string) $data['backup_window_start'],
            'backup_window_end' => fn () => (string) $data['backup_window_end'],
            'backups_per_node' => fn () => (int) $data['backups_per_node'],
            'backups_per_storage' => fn () => (int) $data['backups_per_storage'],
            'backup_downloads' => fn () => (int) $data['backup_downloads'],
            'download_url' => fn () => ($url = $optionalString('download_url')) === null ? null : strtolower(rtrim($url, '/')),
            'backups_keep_terminated_days' => fn () => (int) $data['backups_keep_terminated_days'],
            'verify_dns_name' => fn () => ($name = $optionalString('verify_dns_name')) === null ? null : strtolower($name),
            'panel_networks' => fn () => NetworkList::canonical($optionalString('panel_networks')),
            'session_lifetime_minutes' => fn () => (int) $data['session_lifetime_minutes'],
            'update_checks' => fn () => (bool) $data['update_checks'],
            'internet_time' => fn () => (bool) $data['internet_time'],
            'time_sources' => fn () => self::lines((string) $data['time_sources']),
            'protected_networks' => fn () => NetworkList::canonical($optionalString('protected_networks')),
            'drift_stopped_grace_minutes' => fn () => (int) $data['drift_stopped_grace_minutes'],
            'timezone' => fn () => (string) $data['timezone'],
            'audit_retention_days' => fn () => (int) $data['audit_retention_days'],
            'error_sample_retention_days' => fn () => (int) $data['error_sample_retention_days'],
            'error_retention_days' => fn () => (int) $data['error_retention_days'],
            'storage_warning_percent' => fn () => (int) $data['storage_warning_percent'],
            'storage_critical_percent' => fn () => (int) $data['storage_critical_percent'],
            'console_max_minutes' => fn () => (int) $data['console_max_minutes'],
            'component_checks' => fn () => (bool) $data['component_checks'],
            'dashboard_refresh_seconds' => fn () => (int) $data['dashboard_refresh_seconds'],
            'alert_iowait_percent' => fn () => (int) $data['alert_iowait_percent'],
            'alert_memory_percent' => fn () => (int) $data['alert_memory_percent'],
            'alert_ip_pool_percent' => fn () => (int) $data['alert_ip_pool_percent'],
            'alert_forecast_days' => fn () => (int) $data['alert_forecast_days'],
            'disk_read_minutes' => fn () => (int) $data['disk_read_minutes'],
            'disk_life_warning_percent' => fn () => (int) $data['disk_life_warning_percent'],
            'disk_life_critical_percent' => fn () => (int) $data['disk_life_critical_percent'],
            'disk_temperature_warning' => fn () => (int) $data['disk_temperature_warning'],
            'disk_temperature_critical' => fn () => (int) $data['disk_temperature_critical'],
            'console_idle_minutes' => fn () => (int) $data['console_idle_minutes'],
            'console_keyboard' => fn () => (string) $data['console_keyboard'],
            'docs_url' => fn () => $optionalString('docs_url'),
            'traffic_reset_day' => fn () => (int) $data['traffic_reset_day'],
            'traffic_counted' => fn () => (string) $data['traffic_counted'],
            'traffic_action' => fn () => (string) $data['traffic_action'],
            'traffic_throttle_mbps' => fn () => (int) $data['traffic_throttle_mbps'],
            'usage_cpu_percent' => fn () => $optionalInt('usage_cpu_percent'),
            'usage_memory_percent' => fn () => $optionalInt('usage_memory_percent'),
            'usage_disk_mb_s' => fn () => $optionalInt('usage_disk_mb_s'),
            'usage_network_mbps' => fn () => $optionalInt('usage_network_mbps'),
            'usage_window_minutes' => fn () => (int) $data['usage_window_minutes'],
            'usage_action' => fn () => (string) $data['usage_action'],
            'password_length' => fn () => (int) $data['password_length'],
            'password_characters' => fn () => (string) $data['password_characters'],
            'password_prefix' => fn () => $optionalString('password_prefix'),
            'password_suffix' => fn () => $optionalString('password_suffix'),
            'ssh_keys_max' => fn () => (int) $data['ssh_keys_max'],
            'notifications_enabled' => fn () => (bool) $data['notifications_enabled'],
            'notification_recipients' => fn () => self::addresses((string) ($data['notification_recipients'] ?? '')),
            'notification_throttle_minutes' => fn () => (int) $data['notification_throttle_minutes'],
            'notification_reminder_hours' => fn () => (int) $data['notification_reminder_hours'],
            'brand_name' => fn () => $optionalString('brand_name'),
            'brand_color' => fn () => ($color = $optionalString('brand_color')) === null ? null : strtolower($color),
            'support_email' => fn () => ($email = $optionalString('support_email')) === null ? null : strtolower($email),
            'support_url' => fn () => $optionalString('support_url'),
            'panel_backup_email' => fn () => $optionalString('panel_backup_email'),
            'panel_backup_email_max_mb' => fn () => (int) $data['panel_backup_email_max_mb'],
            'panel_backup_schedule' => fn () => (string) $data['panel_backup_schedule'],
            'panel_backup_time' => fn () => (string) $data['panel_backup_time'],
            'panel_backup_keep' => fn () => (int) $data['panel_backup_keep'],
            'panel_backup_targets' => fn () => array_values(array_unique(array_map(strval(...), (array) ($data['panel_backup_targets'] ?? [])))),
        ];

        foreach (PanelSettings::BACKUP_EMAIL as $key) {
            if (! array_key_exists($key, $data)) {
                unset($values[$key]);
            } elseif (! $this->user()?->hasPermission(Permission::PanelBackupsManage)) {
                abort_unless(PanelSettings::get($key) === $values[$key](), 403);
                // Never overwrite a concurrent change, even with the old value.
                unset($values[$key]);
            }
        }

        // Left out, the list stays as it is; an empty one opens the panel to everyone (docs/adr/0080).
        // Validation refused any change by others than Owners, so nothing of theirs is saved.
        if (! array_key_exists('panel_networks', $data) || ! $this->user()?->isOwner()) {
            unset($values['panel_networks']);
        }

        if (! $this->user()?->isOwner()) {
            $values = array_diff_key($values, array_flip(PanelSettings::OWNERS_ONLY));
        } elseif (! $this->boolean('internet_time')) {
            unset($values['time_sources']);
        }

        // Only the page's category: the other settings keep their values.
        return array_map(fn (callable $value): mixed => $value(), array_intersect_key($values, array_flip($this->fields())));
    }
}

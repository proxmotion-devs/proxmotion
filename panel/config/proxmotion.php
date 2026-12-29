<?php

/*
| Everything here except theme, version, require_admin_two_factor, trusted_proxies,
| reverb_public, console.proxy_secret, console.websocket_url and
| console.ticket_seconds is only a default: once the Panel settings page is
| saved, its values are used (App\Domain\Settings\PanelSettings,
| docs/adr/0038).
*/

return [
    'agent_socket' => env('PROXMOTION_AGENT_SOCKET', '/run/proxmotion-agent/agent.sock'),

    'update_channel' => env('PROXMOTION_CHANNEL'),
    'compose_version' => env('PROXMOTION_VERSION'),
    // Also true for the development stack, which sets no version.
    'container' => (bool) env('PROXMOTION_CONTAINER', is_file('/.dockerenv')),
    'update_checks' => (bool) env('PROXMOTION_UPDATE_CHECKS', true),
    'theme' => env('PANEL_THEME', 'default'),
    'force_default' => env('PANEL_THEME_FORCE_DEFAULT', false),
    'theme_admins' => env('PANEL_THEME_ADMINS', '*'),
    // Each official publisher signs only the theme with the same ID.
    'theme_official' => env('PANEL_THEME_OFFICIAL', true),
    'theme_official_keys' => [
        'material' => 'cZszxN6FiA4L/T31avZznJy8tgpQqCDn/3gxe37bZLw=',
    ],
    'theme_keys' => json_decode((string) env('PANEL_THEME_KEYS', '{}'), true),
    'theme_feed' => env('PANEL_THEME_FEED'),
    // The signed list of approved extensions (docs/adr/0109 §10); false neither downloads nor uses it.
    'extension_catalog' => (bool) env('PROXMOTION_EXTENSION_CATALOG', true),
    // The ssh-ed25519 key of deploy/installer/release-signers.
    'extension_catalog_key' => 'AAAAC3NzaC1lZDI1NTE5AAAAIJt8AmDpJFy9iPn4u6bswEqLETybIkpV0asFWsfdHMVT',

    /*
    |--------------------------------------------------------------------------
    | Version (docs/adr/0054)
    |--------------------------------------------------------------------------
    |
    | From the VERSION file next to composer.json. A release is tagged
    | v<version>, and its images are tagged with the version.
    |
    */

    'version' => is_file(base_path('VERSION')) ? trim((string) file_get_contents(base_path('VERSION'))) : 'dev',

    /*
    |--------------------------------------------------------------------------
    | Require two-factor authentication for administrators
    |--------------------------------------------------------------------------
    |
    | When enabled, administrators must confirm TOTP two-factor authentication
    | before they can open any admin page. Only disable this for local
    | development.
    |
    */

    // Unset: required everywhere except a local development install (APP_ENV=local).
    'require_admin_two_factor' => (bool) env('PROXMOTION_REQUIRE_ADMIN_2FA', env('APP_ENV', 'production') !== 'local'),

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies (docs/adr/0054)
    |--------------------------------------------------------------------------
    |
    | A TLS proxy in front of the panel: comma-separated addresses or CIDRs
    | whose X-Forwarded-For, -Proto, -Host and -Port headers are believed, or
    | * for any. Empty: none, which is right when nginx faces the internet;
    | trusting more lets clients choose the address that API token address
    | limits and rate limits see.
    |
    */

    'trusted_proxies' => env('TRUSTED_PROXIES'),

    /*
    |--------------------------------------------------------------------------
    | Documentation
    |--------------------------------------------------------------------------
    |
    | Where the full guides (the repository's docs/ folder) can be read, e.g.
    | your fork or mirror. The Help page links to it when set.
    |
    */

    // `?: null`: an empty PROXMOTION_DOCS_URL= (as in .env.example) means unset.
    'docs_url' => env('PROXMOTION_DOCS_URL') ?: null,

    /*
    |--------------------------------------------------------------------------
    | Branding (docs/adr/0053)
    |--------------------------------------------------------------------------
    |
    | The panel's name (empty: APP_NAME), its colour as #rrggbb (empty: the
    | default theme) and where customers on the console page get help. The
    | logo and favicon can only be uploaded on Panel settings.
    |
    */

    'branding' => [
        'name' => env('PROXMOTION_BRAND_NAME') ?: null,
        'color' => env('PROXMOTION_BRAND_COLOR') ?: null,
        'support_email' => env('PROXMOTION_SUPPORT_EMAIL') ?: null,
        'support_url' => env('PROXMOTION_SUPPORT_URL') ?: null,
        'logo' => null,
        'logo_dark' => null,
        'favicon' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Browser console
    |--------------------------------------------------------------------------
    |
    | The console WebSocket is relayed by the console proxy service
    | (deploy/console-proxy, see docs/adr/0002). The proxy authenticates to
    | the panel with the shared secret. The WebSocket URL defaults to
    | /console-ws on the panel's own host.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Provisioning
    |--------------------------------------------------------------------------
    |
    | New servers get the first free VMID from min_vmid upwards (0: from
    | Proxmox's next free ID), e.g. to keep them apart from VMs managed by hand.
    |
    | Creating or reinstalling a server must finish within deadline_minutes
    | of its start, all its waits included (docs/adr/0032).
    |
    | After that, the server checks from inside that verify_dns_name resolves
    | (empty: DNS is not checked). example.com is reserved by IANA and
    | resolves everywhere.
    |
    | Terminated servers stay in the server list (Show deleted servers) for
    | terminated_listed_days after their termination (0: always). Their page,
    | tasks and audit log entries are kept either way.
    |
    */

    'provisioning' => [
        'terminated_listed_days' => (int) env('PROXMOTION_TERMINATED_LISTED_DAYS', 0),
        'min_vmid' => (int) env('PROXMOTION_MIN_VMID', 0),
        'deadline_minutes' => (int) env('PROXMOTION_PROVISIONING_DEADLINE_MINUTES', 120),
        'verify_dns_name' => (string) env('PROXMOTION_VERIFY_DNS_NAME', 'example.com'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Backups (docs/adr/0051)
    |--------------------------------------------------------------------------
    |
    | Taking or restoring a backup must finish within deadline_minutes of its
    | start: large servers can take hours.
    |
    | Scheduled backups (packages' or servers' backup schedule) start between
    | window_start and window_end (HH:MM in the panel's time zone; an end
    | before the start ends on the next day), at most per_node at a time on
    | a node and per_storage on a backup storage. Backups of terminated
    | servers are kept keep_terminated_days (0: deleted with the server).
    |
    */

    'backups' => [
        'deadline_minutes' => (int) env('PROXMOTION_BACKUP_DEADLINE_MINUTES', 360),
        'window_start' => (string) env('PROXMOTION_BACKUP_WINDOW_START', '01:00'),
        'window_end' => (string) env('PROXMOTION_BACKUP_WINDOW_END', '06:00'),
        'per_node' => (int) env('PROXMOTION_BACKUPS_PER_NODE', 1),
        'per_storage' => (int) env('PROXMOTION_BACKUPS_PER_STORAGE', 2),
        'downloads' => (int) env('PROXMOTION_BACKUP_DOWNLOADS', 2),
        // Where customers' download links lead to instead of APP_URL (docs/adr/0086).
        'download_url' => env('PROXMOTION_DOWNLOAD_URL') ?: null,
        'keep_terminated_days' => (int) env('PROXMOTION_BACKUPS_KEEP_TERMINATED_DAYS', 0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Moving servers (docs/adr/0037)
    |--------------------------------------------------------------------------
    |
    | Moves to another cluster or location use Proxmox's remote migration,
    | which Proxmox still calls experimental: they are offered only with
    | cross_cluster on. A move must finish within deadline_minutes (copying
    | disks can take hours); bwlimit_kib limits its transfer (KiB/s, empty:
    | Proxmox's own limit).
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Power (docs/adr/0058)
    |--------------------------------------------------------------------------
    |
    | A suspended server is shut down (suspend_mode "shutdown") or paused with
    | its memory kept on the node ("pause"). Shutting down, for a suspension,
    | a usage limit or the Shutdown button, first asks the guest and cuts the
    | power once shutdown_timeout_seconds have passed.
    |
    */

    'power' => [
        'suspend_mode' => (string) env('PROXMOTION_SUSPEND_MODE', 'shutdown'),
        'shutdown_timeout_seconds' => (int) env('PROXMOTION_SHUTDOWN_TIMEOUT_SECONDS', 120),
    ],

    'moves' => [
        'cross_cluster' => (bool) env('PROXMOTION_CROSS_CLUSTER_MOVES', false),
        'deadline_minutes' => (int) env('PROXMOTION_MOVE_DEADLINE_MINUTES', 720),
        'bwlimit_kib' => env('PROXMOTION_MOVE_BWLIMIT_KIB') !== null && env('PROXMOTION_MOVE_BWLIMIT_KIB') !== '' ? (int) env('PROXMOTION_MOVE_BWLIMIT_KIB') : null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Guest isolation (docs/adr/0034)
    |--------------------------------------------------------------------------
    |
    | Networks servers of every location may not open connections to, e.g.
    | the panel's own address, besides the Proxmox nodes and each location's
    | protected networks. Comma-separated CIDRs or addresses.
    |
    */

    'protected_networks' => array_values(array_filter(array_map('trim', explode(',', (string) env('PROXMOTION_PROTECTED_NETWORKS', ''))))),

    /*
    | Where the staff panel may be opened from (docs/adr/0080), set on
    | Panel settings. Empty: from everywhere. Not an .env variable, since
    | php artisan panel:networks is the way back in.
    */
    'panel_networks' => [],

    // Minutes without a request after which an administrator is signed out.
    'session_lifetime_minutes' => (int) env('SESSION_LIFETIME', 120),

    /*
    |--------------------------------------------------------------------------
    | Drift reports (docs/adr/0005)
    |--------------------------------------------------------------------------
    |
    | Customers may shut their servers down themselves, so an active server
    | whose VM is stopped is only reported after this many minutes.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Audit trail (docs/adr/0067 §5.6)
    |--------------------------------------------------------------------------
    |
    | Entries older than this many days are deleted by the daily
    | audit:prune, which records how many it removed. Only Owners may
    | change it on Panel settings.
    |
    */

    'audit' => [
        'retention_days' => (int) env('PROXMOTION_AUDIT_RETENTION_DAYS', 365),
    ],

    /*
    |--------------------------------------------------------------------------
    | Time (docs/adr/0077)
    |--------------------------------------------------------------------------
    |
    | The panel compares this server's clock with internet time every five
    | minutes (the Date header of at least two of the sources) and corrects its
    | own time, so a wrong server clock does not show in graphs, expiry times
    | and two-factor codes. The time zone is what administrators read and what
    | the backup window and the traffic months follow (Panel settings > General);
    | the database always keeps UTC.
    |
    */

    'time' => [
        'zone' => env('PROXMOTION_TIMEZONE') ?: 'Europe/Istanbul',
        'internet' => (bool) env('PROXMOTION_INTERNET_TIME', true),
        'sources' => array_values(array_filter(array_map('trim', explode(',', (string) env('PROXMOTION_TIME_SOURCES') ?: 'https://www.cloudflare.com,https://www.google.com,https://github.com')))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Error center (docs/adr/0073 §5)
    |--------------------------------------------------------------------------
    |
    | How many days the samples of errors are kept, and the errors
    | themselves since they were last seen. errors:prune deletes older
    | ones every day.
    |
    */

    'errors' => [
        'sample_retention_days' => (int) env('PROXMOTION_ERROR_SAMPLE_RETENTION_DAYS', 30),
        'retention_days' => (int) env('PROXMOTION_ERROR_RETENTION_DAYS', 90),
    ],

    'drift' => [
        'stopped_grace_minutes' => (int) env('PROXMOTION_DRIFT_STOPPED_GRACE_MINUTES', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage health (docs/adr/0047)
    |--------------------------------------------------------------------------
    |
    | A storage, an LVM thin pool's metadata or a disk's rated life used at or
    | above these per cents is a warning, then critical.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Monitoring: the dashboard's live figures and their alerts (docs/adr/0059)
    |--------------------------------------------------------------------------
    */

    'monitoring' => [
        'component_checks' => (bool) env('PROXMOTION_COMPONENT_CHECKS', true),
        'refresh_seconds' => (int) env('PROXMOTION_DASHBOARD_REFRESH_SECONDS', 30),
        'iowait_percent' => (int) env('PROXMOTION_ALERT_IOWAIT_PERCENT', 30),
        'memory_percent' => (int) env('PROXMOTION_ALERT_MEMORY_PERCENT', 85),
        'ip_pool_percent' => (int) env('PROXMOTION_ALERT_IP_POOL_PERCENT', 90),
        // Shown as an alert when a node, storage or IP pool is forecast to be full within this many days; 0: off (docs/adr/0094).
        'forecast_days' => (int) env('PROXMOTION_ALERT_FORECAST_DAYS', 30),
        // Physical disks (docs/adr/0059 §2): read at most this often; life left is Proxmox's wearout.
        'disk_read_minutes' => (int) env('PROXMOTION_DISK_READ_MINUTES', 10),
        'disk_life_warning_percent' => (int) env('PROXMOTION_DISK_LIFE_WARNING_PERCENT', 20),
        'disk_life_critical_percent' => (int) env('PROXMOTION_DISK_LIFE_CRITICAL_PERCENT', 10),
        'disk_temperature_warning' => (int) env('PROXMOTION_DISK_TEMPERATURE_WARNING', 60),
        'disk_temperature_critical' => (int) env('PROXMOTION_DISK_TEMPERATURE_CRITICAL', 70),
    ],

    'storage' => [
        'warning_percent' => (int) env('PROXMOTION_STORAGE_WARNING_PERCENT', 85),
        'critical_percent' => (int) env('PROXMOTION_STORAGE_CRITICAL_PERCENT', 95),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reverb as browsers reach it (docs/adr/0036, 0054)
    |--------------------------------------------------------------------------
    |
    | Sent to the pages when they load, not built into the frontend. Empty:
    | the panel's own host, scheme and port (behind nginx, Reverb is at /app).
    | REVERB_HOST, REVERB_PORT and REVERB_SCHEME are where the panel reaches it.
    |
    */

    'reverb_public' => [
        'host' => env('REVERB_PUBLIC_HOST'),
        'port' => env('REVERB_PUBLIC_PORT'),
        'scheme' => env('REVERB_PUBLIC_SCHEME'),
    ],

    'console' => [
        // What the installers give the proxy as ALLOWED_ORIGINS: CONSOLE_PROXY_ALLOWED_ORIGINS, else APP_URL.
        'allowed_origins' => env('CONSOLE_PROXY_ALLOWED_ORIGINS', env('APP_URL')),
        'proxy_secret' => env('CONSOLE_PROXY_SECRET'),
        'websocket_url' => env('CONSOLE_WEBSOCKET_URL'),
        'ticket_seconds' => 15,
        'max_minutes' => (int) env('CONSOLE_MAX_MINUTES', 60),
        'idle_minutes' => (int) env('CONSOLE_IDLE_MINUTES', 15),
        'keyboard' => 'us',
    ],

    /*
    |--------------------------------------------------------------------------
    | Traffic quotas and usage limits (docs/adr/0039)
    |--------------------------------------------------------------------------
    |
    | Traffic is counted per month from traffic_reset_day (1–28) on;
    | traffic_counted is both (in + out), out or in. A server over its quota
    | is suspended when traffic_action is suspend (none: only recorded).
    |
    | A usage limit (CPU and memory in per cent, disk in MB/s, network in
    | Mbps; empty: off) is exceeded when the server's average over
    | window_minutes reaches it; then action runs: none, stop or suspend.
    |
    */

    'usage' => [
        'traffic_reset_day' => (int) env('PROXMOTION_TRAFFIC_RESET_DAY', 1),
        'traffic_counted' => (string) env('PROXMOTION_TRAFFIC_COUNTED', 'both'),
        'traffic_action' => (string) env('PROXMOTION_TRAFFIC_OVERRUN_ACTION', 'none'),
        'traffic_throttle_mbps' => (int) env('PROXMOTION_TRAFFIC_THROTTLE_MBPS', 100),
        'cpu_percent' => env('PROXMOTION_USAGE_CPU_PERCENT') !== null && env('PROXMOTION_USAGE_CPU_PERCENT') !== '' ? (int) env('PROXMOTION_USAGE_CPU_PERCENT') : null,
        'memory_percent' => env('PROXMOTION_USAGE_MEMORY_PERCENT') !== null && env('PROXMOTION_USAGE_MEMORY_PERCENT') !== '' ? (int) env('PROXMOTION_USAGE_MEMORY_PERCENT') : null,
        'disk_mb_s' => env('PROXMOTION_USAGE_DISK_MB_S') !== null && env('PROXMOTION_USAGE_DISK_MB_S') !== '' ? (int) env('PROXMOTION_USAGE_DISK_MB_S') : null,
        'network_mbps' => env('PROXMOTION_USAGE_NETWORK_MBPS') !== null && env('PROXMOTION_USAGE_NETWORK_MBPS') !== '' ? (int) env('PROXMOTION_USAGE_NETWORK_MBPS') : null,
        'window_minutes' => (int) env('PROXMOTION_USAGE_WINDOW_MINUTES', 60),
        'action' => (string) env('PROXMOTION_USAGE_ACTION', 'none'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Generated root passwords
    |--------------------------------------------------------------------------
    |
    | Used when the panel makes up a root password: a new server ordered
    | without one, a reinstall, a reset without a chosen password. length is
    | the random part (12–64); characters is lower (letters and digits),
    | mixed (also capitals) or symbols (also !@#%+=.-_). prefix and suffix
    | surround the random part.
    |
    */

    'passwords' => [
        'length' => (int) env('PROXMOTION_PASSWORD_LENGTH', 20),
        'characters' => (string) env('PROXMOTION_PASSWORD_CHARACTERS', 'mixed'),
        'prefix' => (string) env('PROXMOTION_PASSWORD_PREFIX', '') === '' ? null : (string) env('PROXMOTION_PASSWORD_PREFIX'),
        'suffix' => (string) env('PROXMOTION_PASSWORD_SUFFIX', '') === '' ? null : (string) env('PROXMOTION_PASSWORD_SUFFIX'),
    ],

    /*
    |--------------------------------------------------------------------------
    | SSH keys of a server (docs/adr/0049)
    |--------------------------------------------------------------------------
    |
    | How many public SSH keys a server may have (1–100), when it is created
    | or reinstalled and on its SSH keys tab, through the API too. Together
    | they may be at most 20 KB, so the guest agent can write them at once.
    |
    */

    'ssh_keys' => [
        'max' => (int) env('PROXMOTION_SSH_KEYS_MAX', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | Email notifications (docs/adr/0044)
    |--------------------------------------------------------------------------
    |
    | Administrators get email about failures and other events they choose
    | under Settings > Notifications; recipients also get every event. Events
    | a scheduled command may raise again (drift, unreachable clusters, failed
    | webhooks) are sent once per throttle_minutes. The mail transport is
    | Laravel's own (MAIL_* in .env) and is never set on Panel settings.
    |
    */

    'notifications' => [
        'enabled' => (bool) env('PROXMOTION_NOTIFICATIONS', false),
        'recipients' => array_values(array_filter(array_map('trim', explode(',', (string) env('PROXMOTION_NOTIFICATION_RECIPIENTS', ''))))),
        'throttle_minutes' => (int) env('PROXMOTION_NOTIFICATION_THROTTLE_MINUTES', 60),
        // Hours after which something that still lasts and nobody acknowledged is sent again; 0 never (docs/adr/0096).
        'reminder_hours' => (int) env('PROXMOTION_NOTIFICATION_REMINDER_HOURS', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Panel backups (docs/adr/0068)
    |--------------------------------------------------------------------------
    |
    | Backups of the panel itself (database, branding, theme packages),
    | encrypted with key (base64: and 32 bytes, never APP_KEY; keep it with
    | APP_KEY outside the panel). Without a key no backup is taken.
    |
    | schedule is none, daily, weekly (Mondays) or monthly (the 1st) at time
    | (HH:MM, the panel's time zone); keep scheduled backups are kept. targets
    | lists the remote targets that get a copy (s3, sftp), each configured
    | below or, by an Owner, on Panel settings (docs/adr/0081).
    |
    */

    'panel_backups' => [
        'key' => env('PROXMOTION_BACKUP_KEY'),
        'schedule' => (string) env('PROXMOTION_BACKUP_SCHEDULE', 'none'),
        'time' => (string) env('PROXMOTION_BACKUP_TIME', '02:30'),
        'keep' => (int) env('PROXMOTION_BACKUP_KEEP', 7),
        'email' => env('PROXMOTION_BACKUP_EMAIL') ?: null,
        'email_max_mb' => (int) env('PROXMOTION_BACKUP_EMAIL_MAX_MB', 15),
        'targets' => array_values(array_filter(array_map('trim', explode(',', (string) env('PROXMOTION_BACKUP_TARGETS', ''))))),
        's3' => [
            'endpoint' => env('PROXMOTION_BACKUP_S3_ENDPOINT'),
            'region' => env('PROXMOTION_BACKUP_S3_REGION', 'us-east-1'),
            'bucket' => env('PROXMOTION_BACKUP_S3_BUCKET'),
            'prefix' => (string) env('PROXMOTION_BACKUP_S3_PREFIX', 'proxmotion'),
            'key' => env('PROXMOTION_BACKUP_S3_KEY'),
            'secret' => env('PROXMOTION_BACKUP_S3_SECRET'),
            'path_style' => (bool) env('PROXMOTION_BACKUP_S3_PATH_STYLE', true),
        ],
        'sftp' => [
            'host' => env('PROXMOTION_BACKUP_SFTP_HOST'),
            'port' => (int) env('PROXMOTION_BACKUP_SFTP_PORT', 22),
            'username' => env('PROXMOTION_BACKUP_SFTP_USERNAME'),
            'password' => env('PROXMOTION_BACKUP_SFTP_PASSWORD'),
            'private_key' => env('PROXMOTION_BACKUP_SFTP_PRIVATE_KEY'),
            'root' => (string) env('PROXMOTION_BACKUP_SFTP_ROOT', 'proxmotion'),
            'host_fingerprint' => env('PROXMOTION_BACKUP_SFTP_HOST_FINGERPRINT'),
        ],
    ],

];

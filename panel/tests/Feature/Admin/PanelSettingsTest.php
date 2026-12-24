<?php

namespace Tests\Feature\Admin;

use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\User;
use App\Provisioning\Moves\ServerMover;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

class PanelSettingsTest extends AdminTestCase
{
    /**
     * @return array<string, mixed>
     */
    private function valid(array $overrides = []): array
    {
        return [
            'suspend_mode' => 'pause',
            'shutdown_timeout_seconds' => 90,
            'cross_cluster_moves' => true,
            'move_deadline_minutes' => 600,
            'move_bwlimit_kib' => 51200,
            'terminated_listed_days' => 90,
            'min_vmid' => 5000,
            'provisioning_deadline_minutes' => 90,
            'backup_deadline_minutes' => 240,
            'backup_window_start' => '22:30',
            'backup_window_end' => '04:00',
            'backups_per_node' => 2,
            'backups_per_storage' => 3,
            'backup_downloads' => 3,
            'download_url' => 'https://Mirror.example.com/',
            'backups_keep_terminated_days' => 14,
            'verify_dns_name' => 'Example.org',
            'panel_networks' => '',
            'session_lifetime_minutes' => 60,
            'update_checks' => false,
            'internet_time' => true,
            'time_sources' => "https://a.example.com\nhttps://b.example.com",
            'protected_networks' => "198.51.100.0/24\n203.0.113.7, 198.51.100.0/24",
            'drift_stopped_grace_minutes' => 30,
            'timezone' => 'Europe/Berlin',
            'audit_retention_days' => 365,
            'error_sample_retention_days' => 30,
            'error_retention_days' => 90,
            'storage_warning_percent' => 80,
            'storage_critical_percent' => 90,
            'component_checks' => false,
            'dashboard_refresh_seconds' => 45,
            'alert_iowait_percent' => 25,
            'alert_memory_percent' => 80,
            'alert_ip_pool_percent' => 95,
            'alert_forecast_days' => 45,
            'disk_read_minutes' => 15,
            'disk_life_warning_percent' => 25,
            'disk_life_critical_percent' => 5,
            'disk_temperature_warning' => 55,
            'disk_temperature_critical' => 65,
            'console_max_minutes' => 45,
            'console_idle_minutes' => 10,
            'console_keyboard' => 'us',
            'docs_url' => 'https://docs.example.com/proxmotion',
            'panel_backup_schedule' => 'daily',
            'panel_backup_time' => '03:15',
            'panel_backup_keep' => 10,
            'panel_backup_targets' => ['s3'],
            'panel_backup_email' => null,
            'panel_backup_email_max_mb' => 15,
            'traffic_reset_day' => 15,
            'traffic_counted' => 'out',
            'traffic_action' => 'suspend',
            'traffic_throttle_mbps' => 50,
            'usage_cpu_percent' => 95,
            'usage_memory_percent' => null,
            'usage_disk_mb_s' => 200,
            'usage_network_mbps' => 800,
            'usage_window_minutes' => 120,
            'usage_action' => 'stop',
            'password_length' => 16,
            'password_characters' => 'lower',
            'password_prefix' => null,
            'password_suffix' => '.example!',
            'ssh_keys_max' => 30,
            'notifications_enabled' => true,
            'notification_recipients' => 'ops@example.com',
            'notification_throttle_minutes' => 30,
            'notification_reminder_hours' => 12,
            'brand_name' => 'Example Cloud',
            'brand_color' => '#2563EB',
            'support_email' => 'Support@Example.com',
            'support_url' => 'https://help.example.com',
            ...$overrides,
        ];
    }

    /**
     * Save one page of Panel settings with its settings from valid().
     */
    private function saveCategory(string $category, array $overrides = []): TestResponse
    {
        $values = array_intersect_key($this->valid($overrides), array_flip(PanelSettings::CATEGORIES[$category]));

        return $this->put(route('admin.settings.update', $category), $values);
    }

    public function test_backup_email_requires_both_permissions_and_fresh_confirmation_and_audits_both_addresses(): void
    {
        $this->assertNull(PanelSettings::get('panel_backup_email'));
        $this->assertSame(15, PanelSettings::get('panel_backup_email_max_mb'));
        $to = ['panel_backup_email' => 'vault@example.com'];
        $editor = User::factory()->withPermissions([Permission::SettingsView, Permission::SettingsManage])->withTwoFactor()->create();
        $this->actingAs($editor);
        $this->saveCategory('backups', $to)->assertForbidden();
        $this->saveCategory('backups', ['panel_backup_email_max_mb' => 50])->assertForbidden();
        $this->saveCategory('backups')->assertSessionHasNoErrors();
        $this->assertSame(10, PanelSettings::get('panel_backup_keep'));
        $this->get(route('admin.settings.edit', 'general'))->assertInertia(fn (Assert $page) => $page
            ->missing('settings.panel_backup_email')->missing('settings.panel_backup_email_max_mb'));

        $this->actingAs(User::factory()->withPermissions([Permission::PanelBackupsManage])->withTwoFactor()->create());
        $this->saveCategory('backups', $to)->assertForbidden();
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $this->saveCategory('backups', $to)->assertRedirect(route('password.confirm'));
        $this->assertNull(PanelSettings::get('panel_backup_email'));
        // What was typed is there again after the password, once, and only on its page.
        $this->get(route('admin.settings.edit', 'backups'))->assertInertia(fn (Assert $page) => $page
            ->where('settings.panel_backup_email', 'vault@example.com')
            ->where('settings.panel_backup_keep', 10)
            ->hasFlash('toast.message', 'Password confirmed. Save the settings again to apply your changes.'));
        $this->get(route('admin.settings.edit', 'backups'))->assertInertia(fn (Assert $page) => $page
            ->where('settings.panel_backup_email', null));
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
        $this->saveCategory('backups', $to)->assertSessionHasNoErrors();
        $this->saveCategory('backups', ['panel_backup_email' => 'other@example.com', 'panel_backup_email_max_mb' => 50])->assertSessionHasNoErrors();
        $entry = AuditLog::query()->where('action', 'settings.updated')->latest('id')->firstOrFail();
        $this->assertSame(['from' => 'vault@example.com', 'to' => 'other@example.com'], $entry->properties['changes']['panel_backup_email']);
        $this->assertSame(50, PanelSettings::get('panel_backup_email_max_mb'));
        $this->saveCategory('backups', ['panel_backup_email' => '', 'panel_backup_email_max_mb' => 1])->assertSessionHasNoErrors();
        $this->assertNull(PanelSettings::get('panel_backup_email'));
    }

    public function test_backup_email_accepts_one_address_and_a_limit_of_one_to_fifty(): void
    {
        foreach ([0, 51, 1.5] as $limit) {
            $this->saveCategory('backups', ['panel_backup_email_max_mb' => $limit])->assertSessionHasErrors('panel_backup_email_max_mb');
        }
        foreach (['invalid', 'one@example.com,two@example.com', "a@example.com\r\nBcc: b@example.com"] as $address) {
            $this->saveCategory('backups', ['panel_backup_email' => $address])->assertSessionHasErrors('panel_backup_email');
        }
    }

    public function test_every_setting_is_on_exactly_one_page()
    {
        $listed = array_merge(...array_values(PanelSettings::CATEGORIES));

        $this->assertSame(count($listed), count(array_unique($listed)));
        // The images are saved by uploading them (docs/adr/0053).
        $this->assertEqualsCanonicalizing(array_keys(PanelSettings::KEYS), [...$listed, ...PanelSettings::UPLOADS]);
    }

    public function test_it_opens_the_first_page()
    {
        $this->get(route('admin.settings.index'))
            ->assertRedirect(route('admin.settings.edit', 'general'));
    }

    public function test_it_shows_the_values_from_env_until_saved()
    {
        config(['proxmotion.moves.cross_cluster' => false, 'proxmotion.provisioning.min_vmid' => 300]);

        $this->get(route('admin.settings.edit', 'servers'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/settings/Edit')
                ->where('category', 'servers')
                ->where('fields', PanelSettings::CATEGORIES['servers'])
                ->where('settings.cross_cluster_moves', false)
                ->where('settings.min_vmid', 300)
                ->where('unsaved', PanelSettings::CATEGORIES['servers'])
                ->where('environment.require_admin_two_factor', true));
    }

    public function test_an_administrator_can_save_only_a_supported_console_keyboard(): void
    {
        $this->saveCategory('general', ['console_keyboard' => 'tr-f'])->assertSessionHasNoErrors();
        $this->assertSame('tr-f', PanelSettings::get('console_keyboard'));

        $this->saveCategory('general', ['console_keyboard' => 'invalid'])->assertSessionHasErrors('console_keyboard');
        $this->assertSame('tr-f', PanelSettings::get('console_keyboard'));
    }

    public function test_only_a_known_time_zone_is_saved(): void
    {
        $this->saveCategory('general', ['timezone' => 'Asia/Baku'])->assertSessionHasNoErrors();
        $this->assertSame('Asia/Baku', PanelSettings::get('timezone'));

        $this->saveCategory('general', ['timezone' => 'Mars/Olympus'])->assertSessionHasErrors('timezone');
        $this->assertSame('Asia/Baku', PanelSettings::get('timezone'));
    }

    public function test_it_refuses_unknown_pages_and_saving_the_env_page()
    {
        $this->get('/admin/settings/nope')->assertNotFound();
        foreach (PanelSettings::MOVED as $old => $page) {
            $this->get("/admin/settings/{$old}")->assertRedirect("/admin/settings/{$page}");
            $this->put("/admin/settings/{$old}", [])->assertMethodNotAllowed();
        }
    }

    public function test_saved_values_win_over_env_and_are_audited()
    {
        config(['proxmotion.moves.cross_cluster' => false]);

        foreach (array_keys(array_filter(PanelSettings::CATEGORIES)) as $category) {
            $this->saveCategory($category)->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->assertTrue(ServerMover::crossClusterEnabled());
        $this->assertSame(5000, PanelSettings::get('min_vmid'));
        $this->assertSame(51200, PanelSettings::get('move_bwlimit_kib'));
        $this->assertSame('example.org', PanelSettings::get('verify_dns_name'));
        $this->assertSame(['198.51.100.0/24', '203.0.113.7'], PanelSettings::get('protected_networks'));
        $this->assertSame(15, PanelSettings::get('traffic_reset_day'));
        $this->assertSame('suspend', PanelSettings::get('traffic_action'));
        $this->assertSame(50, PanelSettings::get('traffic_throttle_mbps'));
        $this->assertSame(95, PanelSettings::get('usage_cpu_percent'));
        $this->assertNull(PanelSettings::get('usage_memory_percent'));
        $this->assertSame('stop', PanelSettings::get('usage_action'));
        $this->assertSame(16, PanelSettings::get('password_length'));
        $this->assertSame('lower', PanelSettings::get('password_characters'));
        $this->assertSame('.example!', PanelSettings::get('password_suffix'));
        $this->assertSame(30, PanelSettings::get('ssh_keys_max'));
        $this->assertSame(80, PanelSettings::get('storage_warning_percent'));
        $this->assertSame(90, PanelSettings::get('storage_critical_percent'));
        $this->assertSame('22:30', PanelSettings::get('backup_window_start'));
        $this->assertSame(14, PanelSettings::get('backups_keep_terminated_days'));
        $this->assertSame('Example Cloud', PanelSettings::get('brand_name'));
        $this->assertSame('#2563eb', PanelSettings::get('brand_color'));
        $this->assertSame('support@example.com', PanelSettings::get('support_email'));
        $this->assertSame(PanelSettings::UPLOADS, PanelSettings::unsaved());

        // .env no longer decides once the page was saved.
        config(['proxmotion.moves.cross_cluster' => false]);
        $this->assertTrue(ServerMover::crossClusterEnabled());

        $entries = AuditLog::query()->where('action', 'settings.updated')->orderBy('id')->get();
        $this->assertSame('daily', PanelSettings::get('panel_backup_schedule'));
        $this->assertSame(['s3'], PanelSettings::get('panel_backup_targets'));
        $this->assertCount(8, $entries);
        $this->assertSame(['from' => false, 'to' => true], $entries->firstWhere(fn (AuditLog $entry): bool => isset($entry->properties['changes']['cross_cluster_moves']))?->properties['changes']['cross_cluster_moves']);
    }

    public function test_a_page_saves_only_its_own_settings()
    {
        config(['proxmotion.provisioning.min_vmid' => 300]);

        // Settings of other pages sent along are ignored.
        $this->put(route('admin.settings.update', 'usage'), [
            ...array_intersect_key($this->valid(), array_flip(PanelSettings::CATEGORIES['usage'])),
            'min_vmid' => 9000,
        ])->assertSessionHasNoErrors();

        $this->assertSame(15, PanelSettings::get('traffic_reset_day'));
        $this->assertSame(300, PanelSettings::get('min_vmid'));
        $this->assertEqualsCanonicalizing(
            array_values(array_diff(array_keys(PanelSettings::KEYS), PanelSettings::CATEGORIES['usage'])),
            PanelSettings::unsaved(),
        );

        $entry = AuditLog::query()->where('action', 'settings.updated')->sole();
        $this->assertArrayNotHasKey('min_vmid', $entry->properties['changes']);
    }

    public function test_empty_optional_fields_are_saved_as_none()
    {
        $empty = [
            'move_bwlimit_kib' => null,
            'terminated_listed_days' => 0,
            'verify_dns_name' => '',
            'protected_networks' => '',
            'docs_url' => '',
        ];

        foreach (['servers', 'security', 'general'] as $category) {
            $this->saveCategory($category, $empty)->assertSessionHasNoErrors();
        }

        $this->assertNull(PanelSettings::get('move_bwlimit_kib'));
        $this->assertNull(PanelSettings::get('verify_dns_name'));
        $this->assertSame([], PanelSettings::get('protected_networks'));
        $this->assertNull(PanelSettings::get('docs_url'));
    }

    public function test_saving_the_same_values_again_is_not_audited()
    {
        $this->saveCategory('servers');
        $this->saveCategory('servers');

        $this->assertSame(1, AuditLog::query()->where('action', 'settings.updated')->count());
    }

    public function test_it_refuses_invalid_values()
    {
        $invalid = [
            'min_vmid' => 50,
            'move_deadline_minutes' => 5,
            'backup_deadline_minutes' => 5,
            'backup_window_start' => '25:00',
            'backup_window_end' => '1 am',
            'backups_per_node' => 0,
            'backups_keep_terminated_days' => 400,
            'verify_dns_name' => 'not a name',
            'protected_networks' => "198.51.100.0/24\nnope",
            'docs_url' => 'http://docs.example.com',
            'traffic_reset_day' => 31,
            'traffic_action' => 'stop',
            'usage_cpu_percent' => 150,
            'usage_window_minutes' => 5,
            // Critical must be above the warning.
            'storage_warning_percent' => 90,
            'storage_critical_percent' => 90,
            'brand_name' => str_repeat('x', 61),
            'brand_color' => '#25e;}',
            'support_email' => 'nope',
            'support_url' => 'http://help.example.com',
        ];

        $this->saveCategory('servers', $invalid)->assertSessionHasErrors(['min_vmid', 'move_deadline_minutes', 'verify_dns_name']);
        $this->saveCategory('backups', $invalid)->assertSessionHasErrors(['backup_deadline_minutes', 'backup_window_start', 'backup_window_end', 'backups_per_node', 'backups_keep_terminated_days']);
        $this->saveCategory('security', $invalid)->assertSessionHasErrors(['protected_networks']);
        $this->saveCategory('general', $invalid)->assertSessionHasErrors(['docs_url', 'storage_critical_percent']);
        $this->saveCategory('usage', $invalid)->assertSessionHasErrors(['traffic_reset_day', 'traffic_action', 'usage_cpu_percent', 'usage_window_minutes']);
        $this->saveCategory('branding', $invalid)->assertSessionHasErrors(['brand_name', 'brand_color', 'support_email', 'support_url']);

        $this->assertSame(array_keys(PanelSettings::KEYS), PanelSettings::unsaved());
    }

    public function test_the_backup_window_is_at_least_thirty_minutes_long()
    {
        $this->saveCategory('backups', ['backup_window_start' => '01:00', 'backup_window_end' => '01:20'])
            ->assertSessionHasErrors(['backup_window_end' => 'The backup window must be at least 30 minutes long.']);
        $this->saveCategory('backups', ['backup_window_start' => '01:00', 'backup_window_end' => '01:00'])
            ->assertSessionHasErrors('backup_window_end');
        // Ending on the next day counts across midnight.
        $this->saveCategory('backups', ['backup_window_start' => '23:50', 'backup_window_end' => '00:20'])
            ->assertSessionHasNoErrors();
        $this->assertSame('00:20', PanelSettings::get('backup_window_end'));
    }

    public function test_a_generated_password_format_needs_three_kinds_of_characters()
    {
        // Letters and digits only: Windows would refuse such passwords.
        $this->saveCategory('servers', ['password_suffix' => null])
            ->assertSessionHasErrors(['password_characters']);

        // A symbol in the suffix makes three kinds.
        $this->saveCategory('servers', ['password_suffix' => '.example!'])
            ->assertSessionHasNoErrors();
    }

    public function test_it_refuses_invalid_password_formats()
    {
        $this->saveCategory('servers', [
            'password_length' => 8,
            'password_characters' => 'digits',
            'password_prefix' => 'a b',
            'password_suffix' => str_repeat('x', 33),
        ])->assertSessionHasErrors(['password_length', 'password_characters', 'password_prefix', 'password_suffix']);

        $this->assertSame(array_keys(PanelSettings::KEYS), PanelSettings::unsaved());
    }

    public function test_guests_cannot_open_or_save_it()
    {
        auth()->logout();

        $this->get(route('admin.settings.edit', 'servers'))->assertRedirect(route('login'));
        $this->saveCategory('servers')->assertRedirect(route('login'));
        $this->assertSame(array_keys(PanelSettings::KEYS), PanelSettings::unsaved());
    }
}

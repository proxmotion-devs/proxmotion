<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Installation\ComponentFeed;
use App\Domain\Installation\PanelUpdates;
use App\Domain\Installation\ProductNotices;
use App\Domain\Installation\UpgradePreflight;
use App\Domain\PanelBackups\BackupKeys;
use App\Domain\Settings\PanelSettings;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Jobs\RefreshProductNotices;
use App\Models\PanelBackup;
use App\Models\PanelUpgrade;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

final class UpdatesTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        config(['proxmotion.monitoring.component_checks' => false, 'proxmotion.version' => '0.1.9-rc.5', 'proxmotion.update_channel' => null, 'proxmotion.notifications.enabled' => true]);
    }

    public function test_security_checks_run_each_quarter_hour_and_can_be_requested_separately(): void
    {
        Queue::fake();
        Http::fake();
        $events = collect(Schedule::events())->filter(fn ($event) => str_contains((string) $event->command, 'components:check') || str_contains((string) $event->command, 'advisories:check'));
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertSame('*/15 * * * *', $event->getExpression());
            $this->assertTrue($event->runInBackground);
            $this->assertTrue($event->onOneServer);
            $this->assertFalse($event->filtersPass(app()));
        }
        $this->post('/admin/updates/check', ['security_only' => true])->assertRedirect();
        Queue::assertNothingPushed();
        PanelSettings::save(['component_checks' => true]);
        $this->post('/admin/updates/check', ['security_only' => true])->assertRedirect();
        Queue::assertCount(2);
        Http::assertNothingSent();
        $this->assertDatabaseHas('audit_logs', ['action' => 'panel.security_checks_queued']);
    }

    private function release(string $version, bool $pre = true): array
    {
        return ['tag_name' => 'v'.$version, 'prerelease' => $pre, 'draft' => false, 'published_at' => '2026-12-15', 'body' => 'Release text'];
    }

    public function test_page_reads_no_network_and_manual_check_matches_host_selection(): void
    {
        Http::fakeSequence()->push([
            $this->release('0.1.9-rc.5', false), $this->release('0.1.9-rc.9'),
            $this->release('0.1.9-rc.10'), $this->release('0.1.8', false),
            $this->release('77.0.0'), $this->release('80.0.0-rc.01'),
            $this->release('3.0.0-alpha.1'), ...array_fill(0, 93, ['draft' => true]),
        ])->push([$this->release('0.1.10-beta.1'), $this->release('0.1.10-beta.1')]);
        $this->get('/admin/updates')->assertOk()->assertInertia(fn (Assert $page) => $page->component('admin/Updates')->where('channel', 'rc')->where('checked', null));
        Http::assertNothingSent();
        $this->post('/admin/updates/check')->assertRedirect(route('admin.updates.index'));
        Http::assertSentCount(2);
        $this->get('/admin/updates')->assertInertia(fn (Assert $page) => $page
            ->where('channels.rc.entries.0.version', '0.1.9-rc.10')
            ->where('channels.beta.entries.0.version', '0.1.10-beta.1')
            ->where('channels.stable.available', false)
            ->where('channels.stable.entries.0.version', '0.1.8')
            ->where('history.0.version', '0.1.9-rc.5')
            ->where('alerts.0.key', 'panel-update'));
        Notification::assertNothingSent();
        $this->assertDatabaseHas('audit_logs', ['action' => 'panel.updates_checked', 'user_id' => $this->admin->id]);
    }

    public function test_failed_page_keeps_successful_snapshot_and_suppresses_stale_alerts(): void
    {
        Http::fakeSequence()->push([$this->release('0.1.9', false)])
            ->push(array_fill(0, 100, $this->release('1.0.0', false)))->push([], 429);
        $updates = app(PanelUpdates::class);
        $this->assertTrue($updates->check());
        $last = $updates->page()['checked'];
        $this->assertSame('0.1.9', $updates->available());
        $this->assertFalse($updates->check());
        $this->assertNull($updates->available());
        $this->assertSame($last, $updates->page()['checked']);
        $this->assertNotNull($updates->page()['failed']);
        $this->assertSame('0.1.9', $updates->page()['channels']['rc']['entries'][0]['version']);
    }

    public function test_scheduled_check_emails_subscribers_once_and_records_installed_changes(): void
    {
        config(['proxmotion.update_channel' => 'beta']);
        $subscriber = User::factory()->create(['notification_events' => ['panel_update']]);
        Http::fake(fn () => Http::response([$this->release('0.1.10-beta.1')]));
        $this->artisan('updates:check')->assertSuccessful();
        $this->travel(2)->days();
        $this->artisan('updates:check')->assertSuccessful();
        Notification::assertSentToTimes($subscriber, AdminAlert::class, 1);
        Notification::assertSentTo($subscriber, AdminAlert::class, fn (AdminAlert $alert) => $alert->event === NotificationEvent::PanelUpdate);
        Notification::assertNotSentTo($this->admin, AdminAlert::class);
        config(['proxmotion.version' => '0.1.10-beta.1']);
        $this->artisan('updates:check')->assertSuccessful();
        $updates = app(PanelUpdates::class);
        $this->assertNull($updates->available());
        $this->assertCount(2, $updates->page()['history']);
    }

    public function test_unauthenticated_requests_cannot_trigger_checks(): void
    {
        Http::fake();
        auth()->logout();
        $this->get('/admin/updates')->assertRedirect();
        $this->post('/admin/updates/check')->assertRedirect();
        Http::assertNothingSent();
    }

    public function test_the_update_center_offers_newer_versions_with_their_checks_and_history(): void
    {
        Http::fake(fn () => Http::response([$this->release('0.1.9-rc.7'), $this->release('0.1.9-rc.6'), $this->release('0.1.9-rc.4')]));
        $this->post('/admin/updates/check');
        $upgrade = new PanelUpgrade;
        $upgrade->forceFill(['from_version' => '0.1.9-rc.4', 'to_version' => '0.1.9-rc.5', 'status' => 'succeeded', 'migrations' => 2, 'started_at' => now(), 'finished_at' => now()])->save();

        $this->get('/admin/updates')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('target', '0.1.9-rc.7')
            ->where('channels.rc.newer', ['0.1.9-rc.7', '0.1.9-rc.6'])
            ->where('upgrades.0.to', '0.1.9-rc.5')
            ->where('upgrades.0.migrations', 2)
            ->where('can.backup', true)
            ->missing('preflight')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('preflight.0.key', 'target')
                ->where('preflight.0.status', 'ok')
                ->where('preflight.1.key', 'requirements')
                ->where('preflight.2.key', 'migrations')
                ->where('preflight.2.status', 'ok')
                ->where('preflight.3.key', 'disk')
                ->where('preflight.4.key', 'backup')
                ->where('preflight.4.status', 'warning')
                ->where('preflight.5.key', 'operations')
                ->where('preflight.5.status', 'ok')));

        // An older release, or a channel without newer ones, is no target.
        $this->get('/admin/updates?target=0.1.9-rc.4')->assertInertia(fn (Assert $page) => $page
            ->where('target', '0.1.9-rc.4')
            ->loadDeferredProps(fn (Assert $reload) => $reload->where('preflight.0.status', 'failed')));
        $this->get('/admin/updates?channel=stable')->assertInertia(fn (Assert $page) => $page
            ->where('target', null)
            ->loadDeferredProps(fn (Assert $reload) => $reload->where('preflight.0.status', 'ok')));
    }

    public function test_the_latest_stable_release_is_up_to_date_and_has_formatted_notes(): void
    {
        config(['proxmotion.version' => '1.0.7']);
        $release = $this->release('1.0.7', false);
        $release['body'] = "# Proxmotion 1.0.7\n\n- **Fixed** updates\n\n[`1.0.6-beta.7`](1.0.6-beta.7.md)\n\n<script>alert(1)</script>";
        Http::fake(fn () => Http::response([$release]));
        $this->post('/admin/updates/check')->assertRedirect();

        $this->get('/admin/updates')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('target', null)
            ->where('channels.stable.available', false)
            ->where('channels.stable.newer', [])
            ->where('channels.stable.entries.0.notes_html', fn (string $html): bool => str_contains($html, '<h1>Proxmotion 1.0.7</h1>') && str_contains($html, '<strong>Fixed</strong>') && ! str_contains($html, '<script>'))
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('preflight.0.status', 'ok')
                ->where('preflight.0.message', 'Up to date: no newer version on this channel.')));

        foreach (['1.0.6', '1.0.7', 'invalid'] as $target) {
            $this->get('/admin/updates?target='.$target)->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $reload) => $reload->where('preflight.0.status', 'failed')));
        }
    }

    public function test_target_checks_distinguish_up_to_date_from_invalid_targets(): void
    {
        $preflight = app(UpgradePreflight::class);
        $target = $preflight->check(null, [])[0];
        $this->assertSame('ok', $target['status']);
        $this->assertFalse(UpgradePreflight::failed([$target]));
        foreach (['0.1.8', '0.1.9-rc.5', 'invalid'] as $version) {
            $target = $preflight->check($version, [$version])[0];
            $this->assertSame('failed', $target['status']);
            $this->assertTrue(UpgradePreflight::failed([$target]));
        }
        $this->assertSame('failed', $preflight->check(null, ['0.1.9-rc.6'])[0]['status']);
    }

    public function test_the_checks_see_a_fresh_verified_backup_and_running_operations(): void
    {
        config(['proxmotion.panel_backups.key' => BackupKeys::generate()]);
        $this->assertSame('There is no panel backup yet. Back up now before the upgrade.', collect(app(UpgradePreflight::class)->check(null, []))->keyBy('key')['backup']['message']);
        $backup = new PanelBackup;
        $backup->forceFill(['uuid' => (string) Str::uuid(), 'kind' => 'manual', 'status' => 'succeeded', 'size_bytes' => 1024, 'panel_version' => '0.1.9-rc.5', 'verified_at' => now(), 'verify_ok' => true])->save();
        $task = new Task;
        $task->forceFill(['server_id' => Server::factory()->create()->id, 'type' => TaskType::Reinstall, 'status' => TaskStatus::Running, 'steps' => []])->save();

        $checks = collect(app(UpgradePreflight::class)->check(null, []))->keyBy('key');

        $this->assertSame('ok', $checks['backup']['status']);
        $this->assertSame('warning', $checks['operations']['status']);
        $this->assertSame(['count' => '1'], $checks['operations']['replace']);

        // Each reason is told apart: a backup that only waits for its check is not a missing one.
        foreach ([
            'has not been checked yet' => ['verified_at' => null, 'verify_ok' => null],
            'did not pass its check' => ['verified_at' => now(), 'verify_ok' => false],
            // Checked today, but taken long ago.
            'is older than 24 hours' => ['verified_at' => now(), 'verify_ok' => true, 'finished_at' => now()->subDays(2)],
        ] as $reason => $state) {
            $backup->forceFill($state)->save();
            $checks = collect(app(UpgradePreflight::class)->check(null, []))->keyBy('key');
            $this->assertSame('warning', $checks['backup']['status']);
            $this->assertStringContainsString($reason, $checks['backup']['message']);
        }
    }

    public function test_a_new_version_reaches_the_notification_centre_without_email(): void
    {
        config(['proxmotion.notifications.enabled' => false]);
        Http::fakeSequence()->push([$this->release('0.1.9-rc.9')]);
        $this->artisan('updates:check')->assertSuccessful();
        $this->assertDatabaseHas('notices', ['event' => 'panel_update']);
        Notification::assertNothingSent();
    }

    public function test_the_page_is_closed_without_the_updates_permission(): void
    {
        $other = User::factory()->withPermissions([Permission::PanelBackupsView])->withTwoFactor()->create();
        $this->actingAs($other)->get('/admin/updates')->assertForbidden();
    }

    public function test_catalog_accepts_only_product_keys_and_rechecks_the_switch(): void
    {
        Queue::fake();
        PanelSettings::save(['component_checks' => true]);
        $this->post('/admin/updates/check', ['security_only' => true, 'catalog_product' => 'custom-host'])->assertSessionHasErrors('catalog_product');
        Queue::assertNothingPushed();
        $this->post('/admin/updates/check', ['security_only' => true, 'catalog_product' => 'qemu'])->assertRedirect();
        Queue::assertPushed(RefreshProductNotices::class, fn ($job) => $job->product === 'qemu');
        PanelSettings::save(['component_checks' => false]);
        (new RefreshProductNotices('qemu'))->handle(app(ComponentFeed::class));
        Http::assertNothingSent();
    }

    public function test_catalog_preserves_version_boundaries_and_last_success_on_failure(): void
    {
        $feed = $this->createMock(ComponentFeed::class);
        $item = json_decode('{"cve":{"id":"CVE-2026-12345","published":"2026-12-25T00:00:00","configurations":[{"nodes":[{"cpeMatch":[{"vulnerable":true,"criteria":"cpe:2.3:a:qemu:qemu:*","versionStartIncluding":"8","versionEndExcluding":"9"}]}]}]}}');
        $feed->expects($this->exactly(3))->method('nvd')->with('QEMU')->willReturn((object) ['totalResults' => 21], (object) ['vulnerabilities' => [$item]], (object) []);
        foreach ([false, true] as $failed) {
            ProductNotices::refresh('qemu', $feed);
            $result = collect(ProductNotices::page($this->admin))->firstWhere('key', 'qemu');
            $this->assertSame($failed, $result['failed']);
            $this->assertSame('Proxmox VE', $result['family']);
            $this->assertSame(['qemu/qemu ≥ 8 < 9'], $result['items'][0]['ranges']);
            $this->assertSame('2026-12-25', $result['items'][0]['published']);
        }
    }
}

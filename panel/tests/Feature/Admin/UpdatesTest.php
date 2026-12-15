<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Installation\PanelUpdates;
use App\Enums\NotificationEvent;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

final class UpdatesTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        config(['proxmotion.version' => '0.1.9-rc.5', 'proxmotion.update_channel' => null, 'proxmotion.notifications.enabled' => true]);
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
}

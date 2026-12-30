<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Domain\Access\AccessScope;
use App\Domain\Notifications\AdminNotifier;
use App\Domain\Notifications\Notices;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Models\BackupJob;
use App\Models\Cluster;
use App\Models\ExtensionDevice;
use App\Models\NetworkStorage;
use App\Models\Node;
use App\Models\Notice;
use App\Models\NoticeDelivery;
use App\Models\Storage;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/** Notices of one lost network storage (docs/adr/0112). */
final class IncidentTest extends ExtensionTestCase
{
    private Cluster $cluster;

    private Node $node;

    private Storage $storage;

    private BackupJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Notification::fake();
        config(['proxmotion.notifications.enabled' => true, 'proxmotion.notifications.recipients' => [], 'proxmotion.notifications.throttle_minutes' => 60, 'proxmotion.notifications.reminder_hours' => 24]);
        $this->cluster = Cluster::factory()->create(['name' => 'dc1']);
        $this->node = Node::factory()->for($this->cluster)->create(['name' => 'pve1']);
        (new NetworkStorage)->forceFill([
            'cluster_id' => $this->cluster->id, 'name' => 'nas', 'type' => 'nfs', 'server' => 'nas.example.com', 'target' => '/pve', 'content' => ['backup'], 'nodes' => [],
        ])->save();
        $this->storage = $this->mount($this->node);
        $this->job = new BackupJob;
        $this->job->forceFill(['cluster_id' => $this->cluster->id, 'kind' => BackupJob::BACKUP, 'external_id' => 'nightly', 'storage' => 'nas'])->save();
    }

    private function mount(Node $node): Storage
    {
        $storage = new Storage;
        $storage->forceFill(['node_id' => $node->id, 'name' => 'nas', 'type' => 'nfs', 'content' => ['backup'], 'is_available' => true, 'health' => 'ok'])->save();

        return $storage;
    }

    private function device(): ExtensionDevice
    {
        $device = new ExtensionDevice;
        $device->forceFill([
            'extension_id' => $this->install($this->package())->id, 'name' => 'Rack NAS', 'host' => 'nas.example.com', 'port' => 443,
            'settings' => [], 'health' => 'ok', 'status' => 'unreachable', 'failed_readings' => 3, 'next_read_at' => now(),
        ])->save();

        return $device;
    }

    private function lose(): void
    {
        $this->storage->forceFill(['is_available' => false, 'unavailable_since' => now(), 'health' => 'warning'])->save();
        app(AdminNotifier::class)->storageUnhealthy($this->cluster, [
            ['Storage :storage on node :node:', ['storage' => 'nas', 'node' => 'pve1', 'network_nodes' => (string) $this->node->id]],
        ]);
    }

    private function restore(): void
    {
        $this->storage->forceFill(['is_available' => true, 'unavailable_since' => null, 'health' => 'ok'])->save();
        app(AdminNotifier::class)->recovered(NotificationEvent::StorageUnhealthy, "cluster:{$this->cluster->id}");
    }

    private function jobFails(): Notice
    {
        $this->job->forceFill(['health' => 'critical', 'health_problems' => [['severity' => 'critical', 'message' => 'The last run failed.', 'replace' => []]]])->save();
        app(AdminNotifier::class)->backupJobUnhealthy($this->job->refresh());

        return $this->notice(NotificationEvent::BackupJobUnhealthy);
    }

    private function notice(NotificationEvent $event): Notice
    {
        return Notice::query()->where('event', $event)->sole();
    }

    /** @param list<Permission> $permissions */
    private function staff(array $permissions, ?Node $scope = null): User
    {
        $user = User::factory()->withTwoFactor()->withPermissions($permissions)->create(['scope_all' => $scope === null, 'locale' => 'en']);
        if ($scope !== null) {
            DB::table('user_scopes')->insert(['user_id' => $user->id, 'scope_type' => AccessScope::NODE, 'scope_id' => $scope->id, 'effect' => AccessScope::INCLUDE]);
        }

        return $user;
    }

    /** @return list<string> */
    private function told(User $user, NotificationEvent $event): array
    {
        return Notification::sent($user, AdminAlert::class, fn (AdminAlert $alert): bool => $alert->event === $event)->map(fn (AdminAlert $alert): string => $alert->kind)->values()->all();
    }

    public function test_a_lost_nas_is_one_incident_and_told_once(): void
    {
        $device = $this->device();
        $admin = User::query()->firstOrFail();
        $this->lose();
        $this->assertNull($this->notice(NotificationEvent::StorageUnhealthy)->incident);
        $this->assertTrue($this->jobFails()->is_held);
        app(AdminNotifier::class)->deviceUnhealthy($device, "device:{$device->id}:reading", 'warning', [], true);

        $this->assertCount(1, Notice::query()->pluck('incident')->unique());
        $incident = Notice::query()->firstOrFail()->incident;
        $this->assertNotNull($incident);
        $this->assertSame(['new'], $this->told($admin, NotificationEvent::StorageUnhealthy));
        $this->assertSame([], $this->told($admin, NotificationEvent::BackupJobUnhealthy));
        Notification::assertSentTo($admin, AdminAlert::class, fn (AdminAlert $alert): bool => $alert->event === NotificationEvent::DeviceUnhealthy
            && in_array('Not reachable: storage nas of cluster dc1 on this device. Servers: 0, backups: 0, backup jobs: 1.', $alert->paragraphs(), true));

        $this->get("/admin/notifications?state=all&incident={$incident}")->assertInertia(fn (Assert $page) => $page->has('notices.data', 3)
            ->where('notices.data.0.incident.others', 2)
            ->where('notices.data', fn ($rows): bool => collect($rows)->where('held', true)->count() === 1));
        $this->get('/admin/extensions')->assertOk();
        $this->get("/admin/extensions/{$device->extension->key}/devices/{$device->uuid}")->assertInertia(fn (Assert $page) => $page
            ->has('troubles', 1)->has('troubles.0.related', 2)->where('storages.0.jobs', 1)->missing('storages.0.node_ids'));
        $this->get('/admin')->assertInertia(fn (Assert $page) => $page->where('devices.attention.0.lost_storages', ['nas']));
        $this->assertStringNotContainsString('nas.example.com', (string) json_encode(Notice::query()->pluck('lines')));

        // The storage is back, the job still broken: now it is told, once.
        app(Notices::class)->release();
        $this->assertSame([], $this->told($admin, NotificationEvent::BackupJobUnhealthy));
        $this->restore();
        $this->assertSame(1, app(Notices::class)->release());
        $this->assertSame(0, app(Notices::class)->release());
        $this->assertSame(['new'], $this->told($admin, NotificationEvent::BackupJobUnhealthy));
        app(AdminNotifier::class)->recovered(NotificationEvent::BackupJobUnhealthy, "backup-job:{$this->job->id}");
        $this->assertSame(['new', 'recovered'], $this->told($admin, NotificationEvent::BackupJobUnhealthy));
    }

    public function test_a_job_that_recovers_with_its_storage_is_never_told(): void
    {
        $admin = User::query()->firstOrFail();
        $this->lose();
        $notice = $this->jobFails();
        $this->assertSame($this->notice(NotificationEvent::StorageUnhealthy)->incident, $notice->incident);
        app(AdminNotifier::class)->recovered(NotificationEvent::BackupJobUnhealthy, "backup-job:{$this->job->id}");
        $this->restore();
        app(Notices::class)->release();
        $this->assertSame([], $this->told($admin, NotificationEvent::BackupJobUnhealthy));
        $this->assertSame(['new', 'recovered'], $this->told($admin, NotificationEvent::StorageUnhealthy));
    }

    public function test_a_storage_another_node_reaches_does_not_explain_a_failed_job(): void
    {
        $this->mount(Node::factory()->for($this->cluster)->create(['name' => 'pve2']));
        $this->lose();
        $notice = $this->jobFails();
        $this->assertNull($notice->incident);
        $this->assertFalse($notice->is_held);
        $this->assertSame(['new'], $this->told(User::query()->firstOrFail(), NotificationEvent::BackupJobUnhealthy));
    }

    public function test_whoever_was_not_told_of_the_storage_hears_of_the_job(): void
    {
        $quiet = $this->staff([Permission::NodesView]);
        $quiet->forceFill(['notification_events' => [NotificationEvent::BackupJobUnhealthy->value]])->save();
        $this->lose();
        $this->assertTrue($this->jobFails()->is_held);
        $this->assertSame(['new'], $this->told($quiet, NotificationEvent::BackupJobUnhealthy));
        $this->assertSame([], $this->told(User::query()->firstOrFail(), NotificationEvent::BackupJobUnhealthy));
        $this->restore();
        app(Notices::class)->release();
        $this->assertSame(['new'], $this->told($quiet, NotificationEvent::BackupJobUnhealthy));
        $this->assertSame(['new'], $this->told(User::query()->firstOrFail(), NotificationEvent::BackupJobUnhealthy));
    }

    public function test_storages_in_a_device_alert_need_nodes_and_their_scope(): void
    {
        $device = $this->device();
        $blind = $this->staff([Permission::ExtensionsView]);
        $this->lose();
        app(AdminNotifier::class)->deviceUnhealthy($device, "device:{$device->id}:reading", 'warning', [], true);
        $names = fn (User $user): bool => str_contains(implode(' ', Notification::sent($user, AdminAlert::class, fn (AdminAlert $alert): bool => $alert->event === NotificationEvent::DeviceUnhealthy)->sole()->paragraphs()), 'nas');
        $this->assertFalse($names($blind));
        $this->assertTrue($names(User::query()->firstOrFail()));

        $this->signIn($blind);
        $this->get('/admin/notifications?state=all')->assertInertia(fn (Assert $page) => $page->has('notices.data', 1)->where('notices.data.0.incident', null))->assertDontSee('storage nas');
        $this->get("/admin/extensions/{$device->extension->key}/devices/{$device->uuid}")->assertInertia(fn (Assert $page) => $page->has('troubles.0.related', 0));

        $notice = $this->notice(NotificationEvent::DeviceUnhealthy);
        $far = $this->staff([Permission::ExtensionsView, Permission::NodesView], Node::factory()->create());
        $this->assertStringNotContainsString('storage nas', implode(' ', $notice->alert('new', AccessScope::for($far), $far)->paragraphs()));
        $near = $this->staff([Permission::ExtensionsView, Permission::NodesView], $this->node);
        $this->assertStringContainsString('storage nas', implode(' ', $notice->alert('new', AccessScope::for($near), $near)->paragraphs()));
    }

    public function test_whoever_the_storage_message_did_not_reach_hears_of_the_job_during_the_outage(): void
    {
        $admin = User::query()->firstOrFail();
        $this->lose();
        $this->assertTrue($this->jobFails()->is_held);
        NoticeDelivery::query()->where('notice_id', $this->notice(NotificationEvent::StorageUnhealthy)->id)->update(['status' => 'failed']);

        $this->assertSame(1, app(Notices::class)->release());
        $this->assertSame(0, app(Notices::class)->release());
        $this->assertSame(['new'], $this->told($admin, NotificationEvent::BackupJobUnhealthy));
        $this->assertFalse($this->notice(NotificationEvent::BackupJobUnhealthy)->is_held);
    }
}

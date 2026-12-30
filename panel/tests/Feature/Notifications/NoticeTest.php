<?php

namespace Tests\Feature\Notifications;

use App\Domain\Notifications\AdminNotifier;
use App\Domain\Notifications\Notices;
use App\Domain\Settings\Connections;
use App\Domain\Webhooks\WebhookDns;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Notice;
use App\Models\NoticeDelivery;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The notification centre (docs/adr/0096). */
class NoticeTest extends TestCase
{
    use RefreshDatabase;

    private const array WEBHOOK = [
        'url' => 'https://hooks.example.com/pm?key=url-secret', 'signing_secret' => 'a-signing-secret-of-24-characters',
        'locale' => 'en', 'events' => ['cluster_unreachable'], 'activity' => 'none',
    ];

    private User $admin;

    private Cluster $cluster;

    protected function setUp(): void
    {
        parent::setUp();

        config(['proxmotion.notifications.enabled' => true, 'proxmotion.notifications.recipients' => [], 'proxmotion.notifications.throttle_minutes' => 60, 'proxmotion.notifications.reminder_hours' => 24]);
        $this->mock(WebhookDns::class)->shouldReceive('addresses')->andReturn(['198.51.100.20'])->byDefault();
        Http::preventStrayRequests();
        $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
        $this->cluster = Cluster::factory()->create(['name' => 'Cluster A']);
    }

    private function unreachable(?Cluster $cluster = null): void
    {
        app(AdminNotifier::class)->clusterUnreachable($cluster ?? $this->cluster, 'Connection refused');
    }

    private function recovered(): void
    {
        app(AdminNotifier::class)->recovered(NotificationEvent::ClusterUnreachable, "cluster:{$this->cluster->id}");
    }

    public function test_a_notice_is_kept_while_nothing_is_sent(): void
    {
        config(['proxmotion.notifications.enabled' => false]);
        Notification::fake();

        $this->unreachable();

        $notice = Notice::query()->sole();
        $this->assertSame(['critical', $this->cluster->id, true], [$notice->severity, $notice->cluster_id, $notice->is_scoped]);
        $this->assertSame(0, NoticeDelivery::query()->count());
        Notification::assertNothingSent();
    }

    public function test_the_link_of_a_notice_keeps_its_filters_and_never_leaves_the_panel(): void
    {
        $this->unreachable();
        $notice = Notice::query()->sole();
        $this->actingAs(User::factory()->withTwoFactor()->create());

        foreach (['https://old.example.com/admin/tasks?status=failed' => '/admin/tasks?status=failed', 'https://old.example.com//elsewhere.example.com' => null] as $url => $path) {
            $notice->forceFill(['url' => $url])->save();
            $this->get(route('admin.notices.index'))->assertInertia(fn (Assert $page) => $page->where('notices.data.0.path', $path));
        }
    }

    /** The backup before an upgrade ends before the migration that brings the table. */
    public function test_an_end_before_the_migration_is_not_an_error(): void
    {
        Exceptions::fake();
        Schema::drop('notice_deliveries');
        Schema::drop('notices');

        app(AdminNotifier::class)->recovered(NotificationEvent::PanelBackupFailed);

        Exceptions::assertNothingReported();
    }

    public function test_repeats_are_counted_and_a_lasting_state_stays_one_notice(): void
    {
        Notification::fake();

        $this->unreachable();
        $this->unreachable();
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 1);

        $this->travel(61)->minutes();
        $this->unreachable();
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 2);
        $this->assertSame(3, Notice::query()->sole()->occurrences);
    }

    public function test_the_end_is_told_once_and_a_quiet_return_is_not(): void
    {
        Notification::fake();
        $this->unreachable();
        $this->recovered();
        $this->recovered();

        Notification::assertSentToTimes($this->admin, AdminAlert::class, 2);
        Notification::assertSentTo($this->admin, AdminAlert::class, fn (AdminAlert $alert): bool => $alert->kind === 'recovered' && str_starts_with($alert->title('en'), 'Over: '));

        // Back within the window: nobody is told, neither of it nor of its end.
        $this->unreachable();
        $this->assertNull(Notice::query()->sole()->resolved_at);
        $this->recovered();
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 2);

        // Later it is a new notice.
        $this->travel(2)->hours();
        $this->unreachable();
        $this->assertSame(2, Notice::query()->count());
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 3);
    }

    public function test_reminders_come_until_someone_takes_care(): void
    {
        Notification::fake();
        $this->unreachable();
        $this->assertSame(0, app(Notices::class)->remind());

        $this->travel(25)->hours();
        $this->artisan('notifications:remind')->assertSuccessful();
        Notification::assertSentTo($this->admin, AdminAlert::class, fn (AdminAlert $alert): bool => $alert->kind === 'reminder');
        $this->assertSame(0, app(Notices::class)->remind());

        $this->actingAs($this->admin)->post(route('admin.notices.acknowledge'), ['notices' => [Notice::query()->sole()->uuid]])->assertRedirect();
        $this->travel(25)->hours();
        $this->assertSame(0, app(Notices::class)->remind());
        $this->unreachable();
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 2);
        $this->assertSame($this->admin->name, Notice::query()->sole()->acknowledged_by);
        $this->assertTrue(AuditLog::query()->where('action', 'notification.acknowledged')->exists());
    }

    public function test_reminders_can_be_turned_off(): void
    {
        Notification::fake();
        config(['proxmotion.notifications.reminder_hours' => 0]);
        $this->unreachable();
        $this->travel(30)->days();

        $this->assertSame(0, app(Notices::class)->remind());
    }

    public function test_each_reads_and_acknowledges_only_what_they_may_see(): void
    {
        Notification::fake();
        $other = Cluster::factory()->create(['name' => 'Cluster B']);
        $this->unreachable();
        $this->unreachable($other);
        app(AdminNotifier::class)->panelUpdate('9.9.9');

        $scoped = User::factory()->withPermissions([Permission::ClustersView, Permission::ErrorsResolve])->withTwoFactor()->create();
        $scoped->forceFill(['scope_all' => false])->save();
        DB::table('user_scopes')->insert(['user_id' => $scoped->id, 'scope_type' => 'cluster', 'scope_id' => $this->cluster->id, 'effect' => 'include']);

        $this->actingAs($scoped)->get(route('admin.notices.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/notices/Index')->has('notices.data', 1)
                ->where('notices.data.0.lines.0', fn (string $line): bool => str_contains($line, 'Cluster A'))
                ->where('notices.data.0.deliveries.0.recipient', null));
        $this->post(route('admin.notices.acknowledge'), ['notices' => Notice::query()->pluck('uuid')->all()])->assertRedirect();
        $this->assertSame(1, Notice::query()->whereNotNull('acknowledged_at')->count());

        $this->actingAs($this->admin)->get(route('admin.notices.index', ['state' => 'all']))
            ->assertInertia(fn (Assert $page) => $page->has('notices.data', 3)->where('notices.data.2.deliveries.0.recipient', $this->admin->email));
        $this->get(route('admin.notices.index', ['category' => 'panel']))->assertInertia(fn (Assert $page) => $page->has('notices.data', 1));
        $this->get(route('admin.notices.index', ['severity' => 'x']))->assertSessionHasErrors('severity');

        $this->actingAs(User::factory()->withPermissions([Permission::ClustersView])->withTwoFactor()->create())
            ->post(route('admin.notices.acknowledge'), ['notices' => [Notice::query()->first()->uuid]])->assertForbidden();
    }

    public function test_the_history_says_how_each_message_ended(): void
    {
        $this->unreachable();
        Connections::save('webhook', self::WEBHOOK);
        config(['proxmotion.notifications.enabled' => false]);
        Http::fake(['hooks.example.com/*' => Http::response(['message' => 'no url-secret'], 500)]);
        // The synchronous queue of tests runs the job at once and passes its failure on.
        $this->recovered();

        $rows = NoticeDelivery::query()->get()->keyBy('channel');
        $this->assertSame('sent', $rows['mail']->status);
        $this->assertSame($this->admin->email, $rows['mail']->recipient);
        $this->assertSame('failed', $rows['webhook']->status);
        $this->assertSame('HTTP 500', $rows['webhook']->error);

        (new AdminAlert(null, 'x'))->failed();
        $alert = Notice::query()->sole()->alert();
        $alert->delivery = $rows['mail']->id;
        $alert->failed();
        $this->assertSame('failed', $rows['mail']->fresh()->status);
    }

    public function test_the_webhook_is_signed_and_carries_the_notice(): void
    {
        config(['proxmotion.notifications.enabled' => false]);
        Notification::fake();
        Connections::save('webhook', self::WEBHOOK);
        Http::fake(['hooks.example.com/*' => Http::response('', 204)]);

        $this->unreachable();
        $this->recovered();

        $uuid = Notice::query()->sole()->uuid;
        $kinds = [];
        Http::assertSentCount(2);
        Http::assertSent(function (Request $request) use ($uuid, &$kinds): bool {
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $request->header('Proxmotion-Signature')[0], $signature);
            $kinds[] = $request['kind'];

            return $request['id'] === $uuid && $request['type'] === 'cluster_unreachable' && $request['severity'] === 'critical'
                && hash_equals(hash_hmac('sha256', $signature[1].'.'.$request->body(), self::WEBHOOK['signing_secret']), $signature[2])
                && ! str_contains($request->body(), 'secret');
        });
        $this->assertSame(['new', 'recovered'], $kinds);
        $this->assertSame(['sent', 'sent'], NoticeDelivery::query()->pluck('status')->all());
    }

    public function test_the_webhook_needs_a_public_https_address_and_a_long_secret(): void
    {
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $route = route('admin.settings.connections.update', 'webhook');

        foreach (['http://hooks.example.com/x', 'https://127.0.0.1/x', 'https://user:pw@hooks.example.com/', ''] as $url) {
            $this->put($route, [...self::WEBHOOK, 'url' => $url])->assertSessionHasErrors('url');
        }
        $this->put($route, [...self::WEBHOOK, 'signing_secret' => 'short'])->assertSessionHasErrors('signing_secret');
        $this->put($route, self::WEBHOOK)->assertSessionHasNoErrors();

        // Another address never gets the old secret.
        $this->put($route, [...self::WEBHOOK, 'url' => 'https://other.example.com/x', 'signing_secret' => ''])->assertSessionHasErrors('signing_secret');
        $this->put($route, [...self::WEBHOOK, 'url' => '', 'signing_secret' => '', 'locale' => 'tr'])->assertSessionHasNoErrors();
        $this->assertSame([self::WEBHOOK['url'], self::WEBHOOK['signing_secret'], 'tr'], [Connections::saved('webhook')['url'], Connections::saved('webhook')['signing_secret'], Connections::saved('webhook')['locale']]);

        $page = (string) $this->get(route('admin.settings.connections.edit', 'webhook'))->assertOk()->getContent();
        $this->assertStringNotContainsString('url-secret', $page);
        $this->assertStringNotContainsString(self::WEBHOOK['signing_secret'], $page.AuditLog::query()->get()->toJson());
    }
}

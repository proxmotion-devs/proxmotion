<?php

declare(strict_types=1);

namespace Tests\Feature\Errors;

use App\Domain\Dashboard\Attention;
use App\Domain\Errors\ErrorCode;
use App\Domain\Errors\ErrorEvent;
use App\Domain\Errors\ErrorRecorder;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Http\Requests\Admin\PanelSettingsRequest;
use App\Models\AuditLog;
use App\Models\ErrorGroup;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\AdminTestCase;

/**
 * The Errors page: who sees what, resolving for oneself, browser reports,
 * the bell and the mail (docs/adr/0073 §2, 4, 5).
 */
class ErrorCenterTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Opening the page looks at the panel's own health after the response; not in these tests.
        Cache::lock('errors:collect-page', 60)->get();
    }

    private function record(ErrorCode $code, ?Server $server = null, string $message = 'It broke'): ErrorGroup
    {
        app(ErrorRecorder::class)->capture(fn (): ErrorEvent => ErrorEvent::make($code, 'panel', null, $server, $message));

        return ErrorGroup::query()->where('code', $code->value)->where('subject_uuid', $server?->uuid)->sole();
    }

    /**
     * @return list<string>
     */
    private function listed(string $query = ''): array
    {
        $codes = [];
        $this->get(route('admin.errors.index').$query)->assertOk()->assertInertia(function (Assert $page) use (&$codes): void {
            $codes = array_column($page->toArray()['props']['errors']['data'], 'code');
        });

        return $codes;
    }

    public function test_the_page_explains_an_error_and_links_its_record(): void
    {
        $server = Server::factory()->create();
        $group = $this->record(ErrorCode::VmLocked, $server, '<b>locked</b>');

        $this->assertSame(['vm_locked'], $this->listed());
        $this->get(route('admin.errors.show', $group))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/errors/Show')
            ->where('error.title', 'The VM is locked in Proxmox')
            ->has('error.steps', 2)
            ->where('error.href', route('admin.servers.show', $server))
            ->where('samples.0.sample', '<b>locked</b>')
            ->where('canResolve', true));
    }

    public function test_filters_and_the_search_find_errors_literally(): void
    {
        $this->record(ErrorCode::VmLocked, message: '100% stuck');
        $this->record(ErrorCode::StorageFull, message: 'full');

        $this->assertSame(['vm_locked'], $this->listed('?q='.urlencode('100%')));
        $this->assertSame([], $this->listed('?q='.urlencode("_' or 1=1")));
        $this->assertSame(['storage_full'], $this->listed('?severity=critical'));
        $this->assertSame(['storage_full'], $this->listed('?code=storage_full'));
        $this->get(route('admin.errors.index').'?code=nope')->assertSessionHasErrors('code');
    }

    public function test_resolving_hides_only_what_was_seen_and_only_for_oneself(): void
    {
        $group = $this->record(ErrorCode::VmLocked);
        $other = User::factory()->withTwoFactor()->create();

        $this->post(route('admin.errors.resolve', $group), ['generation' => $group->generation])->assertRedirect();
        $this->assertSame([], $this->listed());
        $this->assertSame(['vm_locked'], $this->listed('?state=resolved'));
        $this->actingAs($other)->assertSame(['vm_locked'], $this->listed());

        // It happens again.
        $this->record(ErrorCode::VmLocked);
        $this->actingAs($this->admin)->assertSame(['vm_locked'], $this->listed());

        // An occurrence after the page was opened is not hidden with it.
        $this->post(route('admin.errors.resolve', $group), ['generation' => 1]);
        $this->assertSame(['vm_locked'], $this->listed());

        $this->post(route('admin.errors.resolve', $group), ['generation' => 2]);
        $this->delete(route('admin.errors.reopen', $group))->assertRedirect();
        $this->assertSame(['vm_locked'], $this->listed());
        $this->assertSame([3, 1], [AuditLog::query()->where('action', 'error.resolved')->count(), AuditLog::query()->where('action', 'error.reopened')->count()]);
    }

    public function test_an_error_needs_the_permission_of_its_record(): void
    {
        $server = $this->record(ErrorCode::VmLocked, Server::factory()->create());
        $panel = $this->record(ErrorCode::DatabaseFailed);
        $this->actingAs(User::factory()->withTwoFactor()->withPermissions([Permission::ErrorsView, Permission::ServersView])->create());

        $this->assertSame(['vm_locked'], $this->listed('?state=all'));
        $this->get(route('admin.errors.show', $server))->assertOk();
        $this->get(route('admin.errors.show', $panel))->assertNotFound();
        $this->post(route('admin.errors.resolve', $server), ['generation' => 1])->assertForbidden();

        $this->actingAs(User::factory()->withTwoFactor()->withPermissions([Permission::ServersView])->create());
        $this->get(route('admin.errors.index'))->assertForbidden();
    }

    public function test_errors_outside_the_resource_scope_do_not_exist(): void
    {
        $inside = Server::factory()->create();
        $outside = Server::factory()->create();
        $seen = $this->record(ErrorCode::VmLocked, $inside);
        $hidden = $this->record(ErrorCode::VmLocked, $outside);
        $global = $this->record(ErrorCode::DatabaseFailed);
        $limited = User::factory()->withTwoFactor()->create(['role_id' => Role::named('System administrator')->id, 'scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $limited->id, 'scope_type' => 'node', 'scope_id' => $inside->node_id, 'effect' => 'include']);
        $this->actingAs($limited);

        $this->get(route('admin.errors.index'))->assertInertia(fn (Assert $page) => $page->has('errors.data', 1)->where('errors.data.0.uuid', $seen->uuid)->where('codes', ['vm_locked']));

        foreach ([$hidden, $global] as $group) {
            $this->get(route('admin.errors.show', $group))->assertNotFound();
            $this->post(route('admin.errors.resolve', $group), ['generation' => 1])->assertNotFound();
        }
    }

    public function test_the_bell_counts_unresolved_errors(): void
    {
        $group = $this->record(ErrorCode::DatabaseFailed);
        $alert = fn (): ?array => collect(app(Attention::class)->items($this->admin))->firstWhere('key', 'errors');

        $this->assertSame(['critical', 1], [$alert()['level'] ?? null, $alert()['count'] ?? null]);

        $this->post(route('admin.errors.resolve', $group), ['generation' => 1]);
        $this->assertNull($alert());
    }

    public function test_an_ignored_alert_returns_when_an_error_comes_back_not_on_repeats(): void
    {
        $signature = fn (): ?string => app(Attention::class)->signatures($this->admin)['errors'];
        $group = $this->record(ErrorCode::DatabaseFailed);
        $first = $signature();
        $this->record(ErrorCode::DatabaseFailed);
        $this->assertSame($first, $signature());

        $group->refresh()->forceFill(['recovered_at' => now()])->save();
        $this->assertNull($signature());
        $this->record(ErrorCode::DatabaseFailed);
        $recovered = $signature();
        $this->assertNotContains($recovered, [null, $first]);

        $this->post(route('admin.errors.resolve', $group), ['generation' => 3]);
        $this->record(ErrorCode::DatabaseFailed);
        $this->assertNotContains($signature(), [null, $first, $recovered]);
    }

    public function test_browser_reports_are_bounded_and_limited(): void
    {
        $report = ['message' => 'TypeError: x is undefined', 'asset' => 'app-1a2b.js', 'line' => 4, 'column' => 10];
        $this->postJson(route('admin.errors.browser'), $report)->assertNoContent();
        $this->assertSame(['asset' => 'app-1a2b.js', 'line' => '4:10'], ErrorGroup::query()->sole()->parameters);

        $this->postJson(route('admin.errors.browser'), [...$report, 'asset' => 'https://evil.example/x.js'])->assertUnprocessable();

        for ($i = 0; $i < 8; $i++) {
            $this->postJson(route('admin.errors.browser'), $report)->assertNoContent();
        }

        $this->postJson(route('admin.errors.browser'), $report)->assertTooManyRequests();
        auth()->logout();
        $this->postJson(route('admin.errors.browser'), $report)->assertUnauthorized();
    }

    public function test_a_serious_error_is_mailed_without_what_it_said(): void
    {
        Notification::fake();
        PanelSettings::save(['notifications_enabled' => true]);
        $this->record(ErrorCode::StorageFull, message: 'internal-host.example.com is full');

        Notification::assertSentTo($this->admin, AdminAlert::class, fn (AdminAlert $alert): bool => ! str_contains((string) json_encode($alert->toMail($this->admin)->toArray()), 'internal-host'));
        $this->record(ErrorCode::MailDeliveryFailed);
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 1);
    }

    public function test_only_unrestricted_administrators_change_how_long_errors_are_kept(): void
    {
        $limited = User::factory()->withTwoFactor()->create(['role_id' => Role::named('System administrator')->id, 'scope_all' => false]);

        $this->assertNotSame([], $this->retentionErrors($limited, 45));
        $this->assertSame([], $this->retentionErrors($limited, 90));
        $this->assertSame([], $this->retentionErrors($this->admin, 45));

        // An Owner sees every resource whatever the column says.
        $this->admin->forceFill(['scope_all' => false])->save();
        $this->assertSame([], $this->retentionErrors($this->admin, 45));
    }

    /**
     * @return list<string>
     */
    private function retentionErrors(User $user, int $days): array
    {
        $request = PanelSettingsRequest::create('/', 'PUT', ['error_retention_days' => $days]);
        $request->setUserResolver(fn (): User => $user);
        $validator = validator($request->all(), []);
        $request->withValidator($validator);

        return $validator->errors()->get('error_retention_days');
    }
}

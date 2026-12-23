<?php

namespace Tests\Feature\Admin;

use App\Domain\Access\AccessScope;
use App\Domain\Settings\PanelSettings;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Node;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/**
 * The append-only activity log (docs/adr/0067 §5): snapshots of actor and
 * subject, who may read which entries, auth events, refusals, export and
 * retention.
 */
class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private Node $ist1;

    private Node $ber1;

    private Server $onIst1;

    private Server $onBer1;

    protected function setUp(): void
    {
        parent::setUp();

        $istanbul = Location::factory()->create(['name' => 'Istanbul']);
        $berlin = Location::factory()->create(['name' => 'Berlin']);
        $this->ist1 = Node::factory()->create(['cluster_id' => Cluster::factory()->create(['location_id' => $istanbul->id])->id]);
        $this->ber1 = Node::factory()->create(['cluster_id' => Cluster::factory()->create(['location_id' => $berlin->id])->id]);
        $this->onIst1 = Server::factory()->create(['node_id' => $this->ist1->id, 'hostname' => 'alpha.example.com', 'vmid' => 4101]);
        $this->onBer1 = Server::factory()->create(['node_id' => $this->ber1->id, 'hostname' => 'charlie.example.com', 'vmid' => 4102]);
    }

    private function auditor(?Node $only = null): User
    {
        $user = User::factory()->withTwoFactor()->create([
            'role_id' => Role::named('Auditor')->id,
            'scope_all' => $only === null,
        ]);

        if ($only !== null) {
            DB::table('user_scopes')->insert(['user_id' => $user->id, 'scope_type' => AccessScope::NODE, 'scope_id' => $only->id, 'effect' => AccessScope::INCLUDE]);
        }

        return $user;
    }

    public function test_an_entry_keeps_what_was_known_of_actor_and_subject(): void
    {
        $owner = User::factory()->withTwoFactor()->create(['name' => 'Ada Admin', 'email' => 'ada@example.com']);
        $pool = IpPool::factory()->create();
        $pool->addresses()->create(['address' => '192.0.2.10'])->forceFill(['server_id' => $this->onIst1->id, 'is_primary' => true])->save();

        $entry = AuditLog::record('server.reinstalled', $owner, $this->onIst1, ['template' => 'Debian 13'], '198.51.100.7');

        $this->assertSame($owner->uuid, $entry->actor_uuid);
        $this->assertSame('Ada Admin', $entry->actor_name);
        $this->assertSame('ada@example.com', $entry->actor_email);
        $this->assertSame('Owner', $entry->actor_role);
        $this->assertSame($this->onIst1->uuid, $entry->subject_uuid);
        $this->assertSame('alpha.example.com', $entry->subject_label);
        $this->assertSame(4101, $entry->subject_vmid);
        $this->assertSame(['192.0.2.10'], $entry->subject_addresses);
        $this->assertSame([$this->ist1->cluster->location_id, $this->ist1->cluster_id, $this->ist1->id], [$entry->location_id, $entry->cluster_id, $entry->node_id]);
        $this->assertSame('succeeded', $entry->result);

        // Renaming and deleting later leave the entry as it was.
        $owner->forceFill(['name' => 'Someone else'])->save();
        $this->onIst1->forceFill(['hostname' => 'renamed.example.com'])->save();
        $fresh = AuditLog::query()->findOrFail($entry->id);
        $this->assertSame('Ada Admin', $fresh->actor_name);
        $this->assertSame('alpha.example.com', $fresh->subject_label);
    }

    public function test_a_token_entry_names_its_billing_system_and_source(): void
    {
        $token = ApiToken::factory()->create(['name' => 'whmcs-main']);

        $entry = AuditLog::record('server.suspended', $token, $this->onIst1);

        $this->assertSame('whmcs-main', $entry->actor_name);
        $this->assertSame($token->billing_system_id, $entry->billing_system_id);
        $this->assertSame('api', $entry->source);
        $this->assertNull($entry->actor_email);
    }

    public function test_entries_are_never_changed_or_deleted_through_the_model(): void
    {
        $entry = AuditLog::record('server.created', null, $this->onIst1);

        $this->assertThrows(fn () => $entry->forceFill(['action' => 'server.other'])->save(), LogicException::class);
        $this->assertThrows(fn () => $entry->delete(), LogicException::class);
        $this->assertDatabaseHas('audit_logs', ['id' => $entry->id, 'action' => 'server.created']);
    }

    public function test_a_limited_reader_sees_only_entries_of_its_scope_and_its_own(): void
    {
        $reader = $this->auditor($this->ist1);
        AuditLog::record('server.rebooted', null, $this->onIst1);
        AuditLog::record('server.rebooted', null, $this->onBer1);
        AuditLog::record('settings.updated', null, null);
        AuditLog::record('profile.updated', $reader, $reader);

        $this->actingAs($reader)->get('/admin/activity')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/activity/Index')
                ->where('entries.total', 2)
                ->where('canExport', true)
                ->where('entries.data.0.action', 'profile.updated')
                ->where('entries.data.1.subject.label', 'alpha.example.com'));

        $this->actingAs($this->auditor())->get('/admin/activity')
            ->assertInertia(fn (Assert $page) => $page->where('entries.total', 4));
    }

    public function test_filters_narrow_the_log_and_wildcards_are_literal(): void
    {
        $reader = $this->auditor();
        AuditLog::record('server.rebooted', null, $this->onIst1);
        AuditLog::record('server.suspended', null, $this->onBer1, [], null, 'failed');
        AuditLog::record('package.updated', null, null);

        $this->actingAs($reader);
        $this->get('/admin/activity?action=server.')->assertInertia(fn (Assert $page) => $page->where('entries.total', 2));
        $this->get('/admin/activity?result=failed')->assertInertia(fn (Assert $page) => $page->where('entries.total', 1));
        $this->get('/admin/activity?q=charlie')->assertInertia(fn (Assert $page) => $page->where('entries.total', 1));
        $this->get('/admin/activity?q=%25')->assertInertia(fn (Assert $page) => $page->where('entries.total', 0));
        $this->get('/admin/activity?subject='.$this->onIst1->uuid)->assertInertia(fn (Assert $page) => $page->where('entries.total', 1));
        $this->get('/admin/activity?action=x%27+or+1%3D1')->assertSessionHasErrors('action');
    }

    public function test_the_export_needs_its_permission_escapes_formulas_and_is_audited(): void
    {
        $reader = $this->auditor();
        $this->onIst1->forceFill(['hostname' => 'alpha.example.com'])->save();
        AuditLog::record('server.rebooted', null, $this->onIst1, ['note' => '=HYPERLINK("x")']);

        $csv = $this->actingAs($reader)->get('/admin/activity/export.csv')->assertOk()->streamedContent();

        $this->assertStringContainsString('server.rebooted', $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'audit.exported', 'user_id' => $reader->id]);

        // Read only sees the log but may not export it; Technical support sees neither.
        $readOnly = User::factory()->withTwoFactor()->create(['role_id' => Role::named('Read only')->id]);
        $this->actingAs($readOnly)->get('/admin/activity')->assertOk();
        $this->actingAs($readOnly)->get('/admin/activity/export.csv')->assertForbidden();
        $support = User::factory()->withTwoFactor()->create(['role_id' => Role::named('Technical support')->id]);
        $this->actingAs($support)->get('/admin/activity')->assertForbidden();
    }

    public function test_a_refused_route_is_recorded_once_a_minute(): void
    {
        $support = User::factory()->withTwoFactor()->create(['role_id' => Role::named('Technical support')->id]);

        $this->actingAs($support)->get('/admin/activity')->assertForbidden();
        $this->actingAs($support)->get('/admin/activity')->assertForbidden();

        $this->assertSame(1, AuditLog::query()->where('action', 'access.denied')->where('user_id', $support->id)->count());
        $entry = AuditLog::query()->where('action', 'access.denied')->firstOrFail();
        $this->assertSame('refused', $entry->result);
        $this->assertSame('admin.activity.index', $entry->properties['route'] ?? null);
    }

    public function test_sign_ins_failures_and_sign_outs_are_recorded_without_secrets(): void
    {
        $user = User::factory()->create(['email' => 'grace@example.com']);

        $this->post('/login', ['email' => 'grace@example.com', 'password' => 'wrong-password-123']);
        $this->post('/login', ['email' => 'nobody@example.com', 'password' => 'typed-secret']);

        $failed = AuditLog::query()->where('action', 'auth.failed')->orderBy('id')->get();
        $this->assertCount(2, $failed);
        $this->assertSame($user->id, $failed[0]->user_id);
        $this->assertNull($failed[1]->user_id);
        $this->assertStringNotContainsString('typed-secret', (string) json_encode(AuditLog::query()->get()->toArray()));
        $this->assertStringNotContainsString('nobody@example.com', (string) json_encode(AuditLog::query()->get()->toArray()));

        $this->actingAs($user)->post('/logout');
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.signed_out', 'user_id' => $user->id]);
    }

    public function test_the_prune_deletes_old_entries_and_records_how_many(): void
    {
        $old = AuditLog::record('server.created', null, $this->onIst1);
        DB::table('audit_logs')->where('id', $old->id)->update(['created_at' => now()->subDays(400)]);
        $recent = AuditLog::record('server.created', null, $this->onBer1);

        $this->artisan('audit:prune')->assertSuccessful();

        $this->assertDatabaseMissing('audit_logs', ['id' => $old->id]);
        $this->assertDatabaseHas('audit_logs', ['id' => $recent->id]);
        $pruned = AuditLog::query()->where('action', 'audit.pruned')->firstOrFail();
        $this->assertSame(1, $pruned->properties['deleted'] ?? null);
        $this->assertSame('scheduler', $pruned->source);
    }

    public function test_only_owners_change_the_retention(): void
    {
        $admin = User::factory()->withTwoFactor()->create(['role_id' => Role::named('System administrator')->id]);

        $this->actingAs($admin)->get('/admin/settings/general');
        $settings = collect(PanelSettings::CATEGORIES['general'])
            ->mapWithKeys(fn (string $key) => [$key => PanelSettings::get($key)])
            ->put('time_sources', implode("\n", PanelSettings::get('time_sources')))->all();

        $this->actingAs($admin)->put('/admin/settings/general', [...$settings, 'audit_retention_days' => 30])
            ->assertSessionHasErrors('audit_retention_days');
        $this->actingAs($admin)->put('/admin/settings/general', $settings)->assertSessionHasNoErrors();

        $owner = User::factory()->withTwoFactor()->create();
        $this->actingAs($owner)->put('/admin/settings/general', [...$settings, 'audit_retention_days' => 30])->assertSessionHasNoErrors();
        $this->assertSame(30, PanelSettings::get('audit_retention_days'));
    }
}

<?php

namespace Tests\Feature\Admin;

use App\Domain\Access\AccessScope;
use App\Domain\Dashboard\Attention;
use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Models\Cluster;
use App\Models\Location;
use App\Models\Node;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Resource scopes of administrators (docs/adr/0067 §2): what lies outside
 * looks missing everywhere, exclusions win, and unrestricted users see all.
 */
class ResourceScopeTest extends TestCase
{
    use RefreshDatabase;

    private Location $istanbul;

    private Location $berlin;

    private Cluster $ist;

    private Cluster $ber;

    private Node $ist1;

    private Node $ist2;

    private Node $ber1;

    private Server $onIst1;

    private Server $onIst2;

    private Server $onBer1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->istanbul = Location::factory()->create(['name' => 'Istanbul']);
        $this->berlin = Location::factory()->create(['name' => 'Berlin']);
        $this->ist = Cluster::factory()->create(['location_id' => $this->istanbul->id, 'name' => 'ist-cluster']);
        $this->ber = Cluster::factory()->create(['location_id' => $this->berlin->id, 'name' => 'ber-cluster']);
        $this->ist1 = Node::factory()->create(['cluster_id' => $this->ist->id, 'name' => 'ist-1']);
        $this->ist2 = Node::factory()->create(['cluster_id' => $this->ist->id, 'name' => 'ist-2']);
        $this->ber1 = Node::factory()->create(['cluster_id' => $this->ber->id, 'name' => 'ber-1']);
        $this->onIst1 = Server::factory()->create(['node_id' => $this->ist1->id, 'hostname' => 'alpha.example.com']);
        $this->onIst2 = Server::factory()->create(['node_id' => $this->ist2->id, 'hostname' => 'bravo.example.com']);
        $this->onBer1 = Server::factory()->create(['node_id' => $this->ber1->id, 'hostname' => 'charlie.example.com']);
    }

    /**
     * @param  list<array{0: string, 1: int, 2: string}>  $rows
     */
    private function limited(array $rows): User
    {
        $user = User::factory()->withTwoFactor()->create([
            'role_id' => Role::named('System administrator')->id,
            'scope_all' => false,
        ]);

        foreach ($rows as [$type, $id, $effect]) {
            DB::table('user_scopes')->insert(['user_id' => $user->id, 'scope_type' => $type, 'scope_id' => $id, 'effect' => $effect]);
        }

        return $user;
    }

    public function test_a_location_include_covers_its_nodes_and_ones_added_later(): void
    {
        $user = $this->limited([[AccessScope::LOCATION, $this->istanbul->id, AccessScope::INCLUDE]]);
        $later = Node::factory()->create(['cluster_id' => $this->ist->id]);

        $scope = AccessScope::for($user);

        $this->assertSame([$this->ist1->id, $this->ist2->id, $later->id], $scope->nodes);
        $this->assertSame([$this->ist->id], $scope->clusters);
        $this->assertSame([$this->istanbul->id], $scope->locations);
    }

    public function test_an_exclusion_wins_over_an_inclusion(): void
    {
        $user = $this->limited([
            [AccessScope::LOCATION, $this->istanbul->id, AccessScope::INCLUDE],
            [AccessScope::NODE, $this->ist2->id, AccessScope::EXCLUDE],
        ]);

        $this->assertSame([$this->ist1->id], AccessScope::for($user)->nodes);
    }

    public function test_an_empty_scope_sees_nothing(): void
    {
        $user = $this->limited([]);

        $scope = AccessScope::for($user);
        $this->assertSame([], $scope->nodes);
        $this->assertFalse($scope->allows($this->onIst1));

        $this->actingAs($user)->get('/admin/servers')->assertInertia(fn (Assert $page) => $page->has('servers.data', 0));
    }

    public function test_records_outside_the_scope_answer_404(): void
    {
        $user = $this->limited([[AccessScope::NODE, $this->ist1->id, AccessScope::INCLUDE]]);

        $this->actingAs($user)->get("/admin/servers/{$this->onIst1->uuid}")->assertOk();
        $this->actingAs($user)->get("/admin/servers/{$this->onIst2->uuid}")->assertNotFound();
        $this->actingAs($user)->get("/admin/servers/{$this->onBer1->uuid}")->assertNotFound();
        $this->actingAs($user)->get("/admin/nodes/{$this->ber1->uuid}")->assertNotFound();
        $this->actingAs($user)->get("/admin/clusters/{$this->ber->uuid}")->assertNotFound();
        $this->actingAs($user)->get("/admin/servers/{$this->onBer1->uuid}/stats")->assertNotFound();
    }

    public function test_lists_and_search_hold_only_records_in_scope(): void
    {
        $user = $this->limited([[AccessScope::CLUSTER, $this->ist->id, AccessScope::INCLUDE]]);

        $this->actingAs($user)->get('/admin/servers')->assertInertia(fn (Assert $page) => $page
            ->has('servers.data', 2)
            ->where('servers.data', fn ($servers) => collect($servers)->pluck('hostname')->sort()->values()->all() === ['alpha.example.com', 'bravo.example.com']));

        $found = $this->actingAs($user)->getJson('/admin/search?search=charlie')->assertOk()->json();
        $this->assertStringNotContainsString('charlie', json_encode($found) ?: '');

        $found = $this->actingAs($user)->getJson('/admin/search?search=alpha')->assertOk()->json();
        $this->assertStringContainsString('alpha', json_encode($found) ?: '');
    }

    public function test_alerts_count_only_records_in_scope(): void
    {
        $this->onBer1->forceFill(['status' => ServerStatus::Error])->save();
        $user = $this->limited([[AccessScope::LOCATION, $this->istanbul->id, AccessScope::INCLUDE]]);

        $alerts = AccessScope::using(AccessScope::for($user), fn () => app(Attention::class)->items($user));
        $this->assertStringNotContainsString('charlie', json_encode($alerts) ?: '');

        $owner = User::factory()->withTwoFactor()->create();
        $all = AccessScope::using(AccessScope::for($owner), fn () => app(Attention::class)->items($owner));
        $this->assertNotSame($alerts, $all);
    }

    public function test_refused_pages_carry_only_alerts_in_scope(): void
    {
        $this->onIst1->forceFill(['status' => ServerStatus::Error])->save();
        $this->onBer1->forceFill(['status' => ServerStatus::Error])->save();
        $user = $this->limited([[AccessScope::LOCATION, $this->istanbul->id, AccessScope::INCLUDE]]);

        // Refused before the admin.scope middleware, and by it.
        foreach ([route('admin.panel-backups.index') => 403, route('admin.servers.show', $this->onBer1) => 404] as $url => $status) {
            $body = (string) $this->actingAs($user)->get($url)->assertStatus($status)->getContent();
            $this->assertStringContainsString('alpha.example.com', $body);
            $this->assertStringNotContainsString('charlie', $body);
        }
    }

    public function test_the_live_channel_refuses_servers_outside_the_scope(): void
    {
        $user = $this->limited([[AccessScope::NODE, $this->ist1->id, AccessScope::INCLUDE]]);
        $this->assertTrue(AccessScope::for($user)->allows($this->onIst1));
        $this->assertFalse(AccessScope::for($user)->allows($this->onBer1));
    }

    public function test_a_limited_administrator_cannot_create_a_location_or_place_outside(): void
    {
        $user = $this->limited([[AccessScope::LOCATION, $this->istanbul->id, AccessScope::INCLUDE]]);

        $this->actingAs($user)->post('/admin/locations', ['name' => 'Paris', 'code' => 'par'])->assertForbidden();
        $this->assertFalse(Location::query()->where('name', 'Paris')->exists());
    }

    public function test_an_unrestricted_user_sees_everything(): void
    {
        $owner = User::factory()->withTwoFactor()->create();

        $this->assertTrue(AccessScope::for($owner)->unrestricted);
        $this->actingAs($owner)->get('/admin/servers')->assertInertia(fn (Assert $page) => $page->has('servers.data', 3));
        $this->actingAs($owner)->get("/admin/servers/{$this->onBer1->uuid}")->assertOk();
    }

    public function test_global_permissions_need_an_unrestricted_scope(): void
    {
        $user = $this->limited([[AccessScope::LOCATION, $this->istanbul->id, AccessScope::INCLUDE]]);
        $user->forceFill(['permissions_allow' => [Permission::SettingsView->value]])->save();

        $this->assertFalse($user->fresh()?->hasPermission(Permission::SettingsView));
    }

    public function test_an_owner_saves_a_limited_scope_and_it_is_audited(): void
    {
        $owner = User::factory()->withTwoFactor()->create();
        $staff = User::factory()->withoutRole()->create();

        $this->actingAs($owner)->put("/admin/users/{$staff->uuid}", [
            'role' => Role::named('Technical support')->uuid,
            'scope_all' => false,
            'scope' => [
                ['type' => 'location', 'id' => $this->istanbul->id, 'effect' => 'include'],
                ['type' => 'node', 'id' => $this->ist2->id, 'effect' => 'exclude'],
                ['type' => 'node', 'id' => 999999, 'effect' => 'include'],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([$this->ist1->id], AccessScope::for($staff->fresh() ?? $staff)->nodes);
        $this->assertSame(2, DB::table('user_scopes')->where('user_id', $staff->id)->count());

        $this->actingAs($owner)->get('/admin/users')->assertInertia(fn (Assert $page) => $page
            ->has('scopeTree', 2)
            ->where('users', fn ($users) => count(collect($users)->firstWhere('uuid', $staff->uuid)['scope']) === 2));

        $this->actingAs($owner)->put("/admin/users/{$staff->uuid}", [
            'scope_all' => false,
            'scope' => [['type' => 'planet', 'id' => 1, 'effect' => 'include']],
        ])->assertSessionHasErrors('scope.0.type');
    }
}

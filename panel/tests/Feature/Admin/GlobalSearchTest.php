<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AppRecipe;
use App\Models\Cluster;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Node;
use App\Models\OsTemplate;
use App\Models\Package;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

final class GlobalSearchTest extends AdminTestCase
{
    private const URL = '/admin/search?search=';

    public function test_results_are_ranked_bounded_and_grouped_without_external_calls(): void
    {
        Http::fake();
        $cluster = Cluster::factory()->create(['name' => 'Bayview']);
        Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'bayview-node']);
        Server::factory()->count(10)->create(['hostname' => 'bayview.example']);
        Location::factory()->create(['name' => 'west-bayview']);
        Package::factory()->create(['name' => 'bayview-plan']);
        OsTemplate::factory()->create(['name' => 'bayview-linux']);
        AppRecipe::factory()->create(['slug' => 'bayview-app']);
        User::factory()->create(['email' => 'bayview@example.org']);
        IpPool::factory()->create(['name' => 'bayview-public']);
        $response = $this->getJson(self::URL.'bayview')->assertOk()->assertJsonPath('incomplete', false)
            ->assertJsonPath('groups.0.type', 'cluster')->assertJsonPath('groups.0.items.0.key', $cluster->uuid)
            ->assertDontSee('bayview@example.org', false)->assertDontSee('"rank"', false);
        $groups = collect($response->json('groups'))->keyBy('type');
        $this->assertCount(9, $groups);
        $this->assertCount(12, $groups->pluck('items')->flatten(1));
        $this->assertTrue($groups['server']['has_more']);
        $this->assertStringContainsString('Bayview', $groups['node']['items'][0]['context']);
        Http::assertNothingSent();
    }

    public function test_visibility_validation_and_shortcuts(): void
    {
        // Everyone chooses their own theme, also without the right to manage themes.
        config(['proxmotion.theme_admins' => '']);
        $this->getJson(self::URL.'cifs')->assertJsonPath('groups.0.items.0.key', 'network-storages');
        $this->getJson(self::URL.'disk space')->assertJsonPath('groups.0.items.0.key', 'storage');
        $this->getJson(self::URL.'vzdump')->assertJsonPath('groups.0.items.0.key', 'server-backups');
        $this->getJson(self::URL.'volume chain')->assertJsonPath('groups.0.items.0.key', 'storage-capabilities');
        $this->getJson(self::URL.'osd')->assertJsonPath('groups.0.items.0.key', 'ceph');
        $this->getJson(self::URL.'multipath')->assertJsonPath('groups.0.items.0.key', 'san');
        $this->getJson(self::URL.'eklenti')->assertJsonPath('groups.0.items.0.key', 'extensions');
        $this->getJson(self::URL.'themes')->assertJsonPath('groups.0.items.0.key', 'themes');
        $this->getJson(self::URL.'yedek')->assertJsonPath('groups.0.items.0.key', 'settings.backups');
        $this->getJson(self::URL.'x')->assertExactJson(['groups' => [], 'incomplete' => false]);
        $this->getJson(self::URL.str_repeat('a', 101))->assertUnprocessable();
        auth()->logout();
        $this->getJson(self::URL.'test')->assertUnauthorized();
    }

    public function test_pool_address_matches_once_and_wildcards_are_literal(): void
    {
        $pool = IpPool::factory()->create();
        foreach (['203.0.113.1', '203.0.113.2'] as $address) {
            $pool->addresses()->create(['address' => $address]);
        }
        $this->getJson(self::URL.'203.0.113.')->assertJsonCount(1, 'groups.0.items')->assertJsonPath('groups.0.type', 'pool');
        $this->getJson(self::URL.'%25_')->assertJsonCount(0, 'groups');
    }

    public function test_one_unavailable_provider_does_not_hide_other_results(): void
    {
        Schema::rename('packages', 'unavailable_packages');
        try {
            $this->getJson(self::URL.'backup')->assertOk()->assertJsonPath('incomplete', true)
                ->assertJsonPath('groups.0.items.0.key', 'settings.backups');
        } finally {
            Schema::rename('unavailable_packages', 'packages');
        }
    }
}

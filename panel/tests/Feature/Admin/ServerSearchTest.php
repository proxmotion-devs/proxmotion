<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\ServerStatus;
use App\Models\IpPool;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Http;

final class ServerSearchTest extends AdminTestCase
{
    private const URL = '/admin/servers/search';

    public function test_suggestions_rank_and_limit_visible_servers_without_contacting_proxmox(): void
    {
        Http::fake();
        Server::factory()->count(9)->create(['hostname' => 'a-web.example']);
        Server::factory()->create(['hostname' => 'web-1']);
        $exact = Server::factory()->create(['hostname' => 'web']);
        Server::factory()->status(ServerStatus::Terminated)->create(['hostname' => 'web']);

        $response = $this->getJson(self::URL.'?search=%20web%20')->assertOk()
            ->assertJsonCount(8, 'data')->assertJsonPath('data.0.uuid', $exact->uuid)
            ->assertJsonPath('data.1.hostname', 'web-1')->assertJsonPath('data.2.hostname', 'a-web.example');
        $this->assertEqualsCanonicalizing(['uuid', 'hostname', 'vmid', 'status', 'node', 'address'], array_keys($response->json('data.0')));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        Http::assertNothingSent();
    }

    public function test_matching_addresses_and_literal_billing_fields(): void
    {
        $server = Server::factory()->create(['vm_name' => 'machine-x', 'external_id' => 'ord%_!', 'external_client_id' => 'buyer-42']);
        Server::factory()->create(['external_id' => 'ordab!']);
        $pool = IpPool::factory()->create();
        foreach (['203.0.113.10', '203.0.113.1', '2001:db8::1'] as $address) {
            $pool->addresses()->create(['address' => $address])->forceFill(['server_id' => $server->id])->save();
        }
        foreach (['machine', 'ord%_!', 'buyer-42', '2001:db8', '203.0.113.1'] as $term) {
            $this->getJson(self::URL.'?search='.rawurlencode($term))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.uuid', $server->uuid);
        }
        $this->getJson(self::URL.'?search=203.0.113.1')->assertJsonPath('data.0.address', '203.0.113.1');
    }

    public function test_uuid_search_matches_active_servers_in_suggestions_and_inventory(): void
    {
        $server = Server::factory()->create();
        Server::factory()->status(ServerStatus::Terminated)->create();

        $this->getJson(self::URL.'?search='.$server->uuid)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.uuid', $server->uuid);
        $this->getJson(self::URL.'?search='.strtoupper(substr($server->uuid, 0, 12)))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.uuid', $server->uuid);
        $this->get('/admin/servers?search='.$server->uuid)
            ->assertOk()->assertInertia(fn ($page) => $page->has('servers.data', 1)->where('servers.data.0.uuid', $server->uuid));
        $this->getJson('/admin/search?search='.$server->uuid)
            ->assertOk()->assertJsonPath('groups.0.items.0.key', $server->uuid);
    }

    public function test_vmids_are_exact_and_may_repeat_across_clusters(): void
    {
        Server::factory()->count(2)->create(['vmid' => 321, 'hostname' => 'host.test']);
        $this->getJson(self::URL.'?search=321')->assertJsonCount(2, 'data');
        $this->getJson(self::URL.'?search=32')->assertJsonCount(0, 'data');
    }

    public function test_throttle_is_scoped_to_the_searching_administrator(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->getJson(self::URL)->assertOk();
        }
        $this->getJson(self::URL)->assertTooManyRequests();
        $this->getJson('/admin/search?search=test')->assertTooManyRequests();
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $this->getJson(self::URL)->assertOk();
    }

    public function test_short_queries_validation_and_authentication(): void
    {
        $this->getJson(self::URL)->assertExactJson(['data' => []]);
        $this->getJson(self::URL.'?search=a')->assertExactJson(['data' => []]);
        $this->getJson(self::URL.'?search[]=ab')->assertUnprocessable();
        $this->getJson(self::URL.'?search='.str_repeat('a', 101))->assertUnprocessable();
        auth()->logout();
        $this->getJson(self::URL.'?search=test')->assertUnauthorized();
    }
}

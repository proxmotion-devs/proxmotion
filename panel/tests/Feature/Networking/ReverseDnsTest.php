<?php

namespace Tests\Feature\Networking;

use App\Domain\Networking\ReverseDns\ForwardDns;
use App\Domain\Networking\ReverseDns\ReverseDnsDrivers;
use App\Domain\Networking\ReverseDns\ReverseDnsFailed;
use App\Domain\Webhooks\WebhookDns;
use App\Jobs\PublishPtr;
use App\Jobs\RemovePtr;
use App\Models\AuditLog;
use App\Models\DnsProvider;
use App\Models\IpAddress;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\IpAllocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\TestCase;

class ReverseDnsTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private Server $server;

    private IpAddress $address;

    private DnsProvider $powerDns;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(['ns1.example.com*' => Http::response(null, 204)]);
        $this->mock(WebhookDns::class)->shouldReceive('addresses')->andReturn(['198.51.100.53'])->byDefault();

        $this->buildInfrastructure();
        $this->server = Server::factory()->for($this->node)->create();
        $this->address = $this->ipv4Pool->addresses()->orderBy('id')->firstOrFail();
        $this->address->forceFill(['server_id' => $this->server->id])->save();

        $this->powerDns = new DnsProvider;
        $this->powerDns->forceFill([
            'name' => 'Our PowerDNS',
            'driver' => 'powerdns',
            'options' => ['api_url' => 'https://ns1.example.com:8081', 'server_id' => 'localhost'],
            'credentials' => ['api_key' => 'secret-pdns-key'],
        ])->save();
    }

    public function test_server_page_only_offers_reverse_dns_for_public_pools(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());
        foreach ([['bridged', true], ['nat', false]] as [$model, $available]) {
            $this->ipv4Pool->forceFill(['network_model' => $model])->save();
            $this->get(route('admin.servers.show', $this->server))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('server.addresses.0.rdns_available', $available));
        }
    }

    private function usePowerDns(bool $requireForward = false): void
    {
        $this->ipv4Pool->forceFill([
            'dns_provider_id' => $this->powerDns->id,
            'reverse_zone' => '113.0.203.in-addr.arpa',
            'rdns_require_forward' => $requireForward,
        ])->save();
    }

    private function setPtr(?string $hostname, ?string $address = null): TestResponse
    {
        return $this->actingAs(User::factory()->withTwoFactor()->create())
            ->from(route('admin.servers.show', $this->server))
            ->post(route('admin.servers.rdns', $this->server), ['address' => $address ?? $this->address->address, 'hostname' => $hostname]);
    }

    public function test_the_ptr_of_a_server_address_is_published_through_powerdns()
    {
        $this->usePowerDns();
        $ptrName = implode('.', array_reverse(explode('.', $this->address->address))).'.in-addr.arpa.';

        $this->setPtr('Mail.Example.com.')->assertSessionHasNoErrors();

        $address = $this->address->refresh();
        $this->assertSame('mail.example.com', $address->ptr);
        $this->assertNotNull($address->ptr_synced_at);

        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && $request->url() === 'https://ns1.example.com:8081/api/v1/servers/localhost/zones/113.0.203.in-addr.arpa.'
            && $request->hasHeader('X-API-Key', 'secret-pdns-key')
            && $request['rrsets'] === [[
                'name' => $ptrName,
                'type' => 'PTR',
                'ttl' => 3600,
                'changetype' => 'REPLACE',
                'records' => [['content' => 'mail.example.com.', 'disabled' => false]],
            ]]);

        $log = AuditLog::query()->sole();
        $this->assertSame('rdns.updated', $log->action);
        $this->assertSame('mail.example.com', $log->properties['to'] ?? null);
    }

    public function test_the_api_key_never_follows_a_redirect()
    {
        $this->usePowerDns();
        // Another host than setUp()'s fake, whose answers would match first.
        $this->powerDns->forceFill(['options' => ['api_url' => 'https://ns2.example.com:8081', 'server_id' => 'localhost']])->save();
        Http::fake([
            'ns2.example.com*' => Http::response(null, 307, ['Location' => 'https://elsewhere.example.net/api/v1/servers/localhost/zones/x']),
            'elsewhere.example.net*' => Http::response(null, 204),
        ]);

        $this->setPtr('mail.example.com');

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'elsewhere.example.net'));
        $this->assertNull($this->address->refresh()->ptr_synced_at, 'A redirect is no success.');
    }

    public function test_an_empty_hostname_removes_the_ptr()
    {
        $this->usePowerDns();
        $this->address->forceFill(['ptr' => 'old.example.com', 'ptr_synced_at' => now()])->save();

        $this->setPtr('');

        $this->assertNull($this->address->refresh()->ptr);
        Http::assertSent(fn (Request $request) => ($request['rrsets'][0]['changetype'] ?? null) === 'DELETE');
    }

    public function test_record_only_pools_keep_the_ptr_pending_for_export()
    {
        $this->setPtr('mail.example.com');

        $address = $this->address->refresh();
        $this->assertSame('mail.example.com', $address->ptr);
        $this->assertNull($address->ptr_synced_at);
        Http::assertNothingSent();

        $admin = User::factory()->withTwoFactor()->create();
        $csv = $this->actingAs($admin)->get(route('admin.ip-pools.rdns-export', $this->ipv4Pool))->streamedContent();
        $this->assertStringContainsString("{$this->address->address},", $csv);
        $this->assertStringContainsString('mail.example.com.,yes', $csv);

        $this->post(route('admin.ip-pools.rdns-mark-applied', $this->ipv4Pool));
        $this->assertNotNull($this->address->refresh()->ptr_synced_at);
    }

    public function test_forward_confirmation_can_be_required()
    {
        $this->usePowerDns(requireForward: true);
        $this->app->instance(ForwardDns::class, new class extends ForwardDns
        {
            public function resolvesTo(string $hostname, string $address): bool
            {
                return $hostname === 'confirmed.example.com';
            }
        });

        $this->setPtr('unconfirmed.example.com')->assertSessionHasErrors('hostname');
        $this->assertNull($this->address->refresh()->ptr);

        $this->setPtr('confirmed.example.com')->assertSessionHasNoErrors();
        $this->assertSame('confirmed.example.com', $this->address->refresh()->ptr);
    }

    public function test_hostnames_are_validated()
    {
        foreach (['localhost', 'bad_name.example.com', '-x.example.com', 'a b.example.com', str_repeat('a', 64).'.example.com'] as $hostname) {
            $this->setPtr($hostname)->assertSessionHasErrors('hostname');
        }

        $this->assertNull($this->address->refresh()->ptr);
    }

    public function test_the_ptr_of_another_servers_address_cannot_be_set()
    {
        $other = $this->ipv4Pool->addresses()->where('id', '!=', $this->address->id)->firstOrFail();

        $this->setPtr('mail.example.com', address: $other->address)->assertSessionHasErrors('address');
        $this->assertNull($other->refresh()->ptr);
    }

    public function test_released_addresses_lose_their_ptr()
    {
        $this->usePowerDns();
        $this->address->forceFill(['ptr' => 'mail.example.com', 'ptr_synced_at' => now()])->save();

        app(IpAllocator::class)->release($this->server);

        $address = $this->address->refresh();
        $this->assertNull($address->server_id);
        $this->assertNull($address->ptr);
        Http::assertSent(fn (Request $request) => ($request['rrsets'][0]['changetype'] ?? null) === 'DELETE');
    }

    public function test_publishing_and_removing_a_ptr_share_the_same_queue_lock()
    {
        $publish = new PublishPtr($this->address->id);
        $remove = new RemovePtr($this->address->ip_pool_id, $this->address->address);

        $this->assertSame($publish->middleware()[0]->getLockKey($publish), $remove->middleware()[0]->getLockKey($remove));
    }

    public function test_ptr_lock_contention_does_not_consume_the_exception_budget(): void
    {
        $this->freezeTime();

        foreach ([new PublishPtr($this->address->id), new RemovePtr($this->address->ip_pool_id, $this->address->address)] as $job) {
            $this->assertSame(0, $job->tries);
            $this->assertSame(5, $job->maxExceptions);
            $this->assertEquals(now()->addHours(6), $job->retryUntil());
        }
    }

    public function test_a_delayed_remove_ptr_job_does_not_wipe_a_reassigned_addresses_new_ptr()
    {
        $this->usePowerDns();
        $this->address->forceFill(['ptr' => 'new-customer.example.com'])->save();

        (new RemovePtr($this->ipv4Pool->id, $this->address->address))->handle(app(ReverseDnsDrivers::class));

        Http::assertNothingSent();
    }

    public function test_admins_manage_dns_providers_and_api_keys_stay_write_only()
    {
        $admin = User::factory()->withTwoFactor()->create();
        $this->actingAs($admin);

        $this->post(route('admin.dns-providers.store'), [
            'name' => 'Second', 'driver' => 'powerdns', 'api_url' => 'https://ns1.example.com:8081', 'server_id' => '', 'api_key' => 'another-secret',
        ])->assertSessionHasNoErrors();
        $created = DnsProvider::query()->where('name', 'Second')->sole();
        $this->assertSame('localhost', $created->options['server_id'] ?? null);

        $this->put(route('admin.dns-providers.update', $created), [
            'name' => 'Renamed', 'driver' => 'powerdns', 'api_url' => 'https://ns1.example.com:8081', 'server_id' => 'localhost', 'api_key' => '',
        ])->assertSessionHasNoErrors();
        $this->assertSame('another-secret', $created->refresh()->credentials['api_key'] ?? null, 'An empty key keeps the stored one.');

        $this->get(route('admin.dns-providers.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/dns-providers/Index')
                ->where('providers.0.has_api_key', true)
                ->missing('providers.0.api_key')
                ->missing('providers.0.credentials'))
            ->assertDontSee('another-secret')
            ->assertDontSee('secret-pdns-key');
    }

    public function test_providers_in_use_cannot_be_deleted()
    {
        $this->usePowerDns();
        $this->actingAs(User::factory()->withTwoFactor()->create());

        $this->delete(route('admin.dns-providers.destroy', $this->powerDns));

        $this->assertModelExists($this->powerDns);
    }

    public function test_the_connection_can_be_tested()
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());

        $this->post(route('admin.dns-providers.test', $this->powerDns));

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://ns1.example.com:8081/api/v1/servers/localhost');
    }

    public function test_the_api_key_never_goes_to_loopback_link_local_metadata_nat64_or_multicast_addresses()
    {
        Http::fake(['*' => Http::response(null, 204)]);

        foreach ([
            'http://127.0.0.1:8081', 'http://localhost:8081', 'http://169.254.169.254', 'http://100.100.100.200', 'http://168.63.129.16',
            'http://[::1]:8081', 'http://[fe80::1]:8081', 'http://[fd00:ec2::254]', 'http://[64:ff9b::a9fe:a9fe]',
            'http://[ff02::1]', 'http://0.0.0.0:8081', 'http://[::ffff:127.0.0.1]:8081', 'file:///etc/passwd',
            'https://user:secret@ns1.example.com', 'https://ns1.example.com?secret=value', 'https://ns1.example.com#fragment',
        ] as $url) {
            $this->powerDns->forceFill(['options' => ['api_url' => $url, 'server_id' => 'localhost']]);

            try {
                app(ReverseDnsDrivers::class)->for($this->powerDns)->test();
                $this->fail("{$url} was not refused.");
            } catch (ReverseDnsFailed $e) {
                $this->assertSame('The PowerDNS API address is not allowed.', $e->getMessage(), $url);
            }
        }

        Http::assertNothingSent();
    }

    public function test_a_name_resolving_to_a_metadata_address_is_refused_and_a_private_lan_address_is_allowed()
    {
        Http::fake(['*' => Http::response(null, 204)]);
        $this->mock(WebhookDns::class)->shouldReceive('addresses')->with('ns1.example.com')->andReturn(['169.254.169.254']);
        $this->expectExceptionObject(new ReverseDnsFailed('The PowerDNS API address is not allowed.'));

        try {
            app(ReverseDnsDrivers::class)->for($this->powerDns)->test();
        } finally {
            Http::assertNothingSent();

            $this->powerDns->forceFill(['options' => ['api_url' => 'http://10.0.0.53:8081', 'server_id' => 'localhost']]);
            app(ReverseDnsDrivers::class)->for($this->powerDns)->test();
            Http::assertSent(fn (Request $request) => $request->url() === 'http://10.0.0.53:8081/api/v1/servers/localhost');
        }
    }

    public function test_provider_rejects_credentials_in_a_url_and_hides_legacy_invalid_urls(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $url = 'https://user:url-secret@ns1.example.com:8081';
        $this->post(route('admin.dns-providers.store'), [
            'name' => 'Invalid', 'driver' => 'powerdns', 'api_url' => $url, 'api_key' => 'test-key',
        ])->assertSessionHasErrors('api_url')->assertSessionMissing('_old_input.api_url');
        $this->powerDns->forceFill(['options' => ['api_url' => $url]])->save();
        $this->get(route('admin.dns-providers.index'))
            ->assertInertia(fn (Assert $page) => $page->where('providers.0.api_url', null))
            ->assertDontSee('url-secret');
    }

    public function test_powerdns_rejects_mixed_dns_answers_and_keeps_lan_support(): void
    {
        Http::fake(['*' => Http::response(null, 204)]);
        $this->mock(WebhookDns::class)->shouldReceive('addresses')->with('ns1.example.com')->andReturn(['192.168.1.53', '169.254.169.254']);
        try {
            app(ReverseDnsDrivers::class)->for($this->powerDns)->test();
            $this->fail('A mixed metadata answer must be refused.');
        } catch (ReverseDnsFailed $e) {
            $this->assertSame('The PowerDNS API address is not allowed.', $e->getMessage());
        }
        Http::assertNothingSent();

        $this->powerDns->forceFill(['options' => ['api_url' => 'http://192.168.1.53:8081', 'server_id' => 'localhost']]);
        app(ReverseDnsDrivers::class)->for($this->powerDns)->test();
        Http::assertSent(fn (Request $request) => $request->url() === 'http://192.168.1.53:8081/api/v1/servers/localhost');
    }

    public function test_powerdns_errors_never_echo_untrusted_response_text(): void
    {
        Http::fake(['ns2.example.com*' => Http::response(['error' => 'echoed-test-key'], 403)]);
        $this->powerDns->forceFill(['options' => ['api_url' => 'https://ns2.example.com:8081', 'server_id' => 'localhost']]);
        $this->expectExceptionObject(new ReverseDnsFailed('PowerDNS answered HTTP 403'));
        app(ReverseDnsDrivers::class)->for($this->powerDns)->test();
    }

    public function test_dot_segments_are_refused_as_server_id()
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());

        foreach (['.', '..'] as $serverId) {
            $this->put(route('admin.dns-providers.update', $this->powerDns), [
                'name' => 'Our PowerDNS', 'driver' => 'powerdns', 'api_url' => 'https://ns1.example.com:8081',
                'server_id' => $serverId, 'api_key' => '',
            ])->assertSessionHasErrors('server_id');
        }

        $this->assertSame('localhost', $this->powerDns->fresh()?->options['server_id']);
    }

    public function test_a_pool_with_a_provider_needs_a_reverse_zone_that_covers_its_network()
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $payload = [
            'name' => $this->ipv4Pool->name,
            'network_model' => 'bridged',
            'gateway' => '203.0.113.1',
            'bridge' => 'vmbr0',
            'nameservers' => [],
            'is_active' => true,
            'dns_provider' => $this->powerDns->uuid,
        ];

        $this->put(route('admin.ip-pools.update', $this->ipv4Pool), $payload)->assertSessionHasErrors('reverse_zone');
        $this->put(route('admin.ip-pools.update', $this->ipv4Pool), [...$payload, 'reverse_zone' => '100.51.198.in-addr.arpa'])->assertSessionHasErrors('reverse_zone');
        $this->put(route('admin.ip-pools.update', $this->ipv4Pool), [...$payload, 'reverse_zone' => '113.0.203.in-addr.arpa.'])->assertSessionHasNoErrors();

        $pool = $this->ipv4Pool->refresh();
        $this->assertSame($this->powerDns->id, $pool->dns_provider_id);
        $this->assertSame('113.0.203.in-addr.arpa', $pool->reverse_zone);
    }

    public function test_a_reverse_zone_must_cover_the_whole_network_not_only_its_first_address()
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $payload = [
            'name' => $this->ipv4Pool->name,
            'network_model' => 'bridged',
            'gateway' => '203.0.113.1',
            'bridge' => 'vmbr0',
            'nameservers' => [],
            'is_active' => true,
            'dns_provider' => $this->powerDns->uuid,
        ];
        $update = fn (string $zone) => $this->put(route('admin.ip-pools.update', $this->ipv4Pool), [...$payload, 'reverse_zone' => $zone]);

        // A /24 zone holds only one half of a /23.
        $this->ipv4Pool->forceFill(['network' => '203.0.112.0/23'])->save();
        $update('112.0.203.in-addr.arpa')->assertSessionHasErrors('reverse_zone');
        $update('0.203.in-addr.arpa')->assertSessionHasNoErrors();

        // A classless zone below a /24 cannot hold its last address.
        $this->ipv4Pool->forceFill(['network' => '203.0.113.0/24'])->save();
        $update('0.113.0.203.in-addr.arpa')->assertSessionHasErrors('reverse_zone');
        $update('113.0.203.in-addr.arpa')->assertSessionHasNoErrors();
        $update('0.203.in-addr.arpa')->assertSessionHasNoErrors();
    }
}

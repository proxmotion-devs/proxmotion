<?php

namespace Tests\Feature\Networking;

use App\Domain\Networking\ReverseDns\CloudflareDnsDriver;
use App\Domain\Networking\ReverseDns\ReverseDnsDrivers;
use App\Domain\Networking\ReverseDns\ReverseDnsFailed;
use App\Domain\Webhooks\WebhookDns;
use App\Models\DnsProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CloudflareDnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_ptr_lifecycle_and_token_verification(): void
    {
        $this->mock(WebhookDns::class)->shouldReceive('addresses')->andReturn(['198.51.100.53']);
        $zone = str_repeat('a', 32);
        $record = str_repeat('b', 32);
        $name = '4.3.2.1.in-addr.arpa';
        $exists = false;
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($zone, $record, $name, &$exists) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-token'));
            $path = parse_url($request->url(), PHP_URL_PATH);
            $result = match (true) {
                str_ends_with($path, '/tokens/verify') => ['status' => 'active'],
                str_ends_with($path, '/zones') => [['id' => $zone, 'name' => '3.2.1.in-addr.arpa']],
                $request->method() === 'GET' => $exists ? [['id' => $record, 'type' => 'PTR', 'name' => $name]] : [],
                default => ['id' => $record],
            };
            if (in_array($request->method(), ['POST', 'PUT'])) {
                $this->assertSame('host.example.org', $request['content']);
                $this->assertSame(300, $request['ttl']);
                $exists = true;
            }
            if ($request->method() === 'DELETE') {
                $exists = false;
            }

            return Http::response(['success' => true, 'result' => $result]);
        });
        $provider = new DnsProvider(['driver' => 'cloudflare']);
        $provider->credentials = ['api_token' => 'test-token'];
        $driver = app(ReverseDnsDrivers::class)->for($provider);
        $this->assertInstanceOf(CloudflareDnsDriver::class, $driver);
        $driver->test();
        $driver->set('3.2.1.in-addr.arpa.', $name.'.', 'Host.Example.Org.');
        $driver->set('3.2.1.in-addr.arpa', $name, 'host.example.org');
        $driver->remove('3.2.1.in-addr.arpa', $name);
        $driver->remove('3.2.1.in-addr.arpa', $name);
        Http::assertSentCount(9);
    }

    public function test_api_errors_do_not_echo_response_secrets(): void
    {
        $this->mock(WebhookDns::class)->shouldReceive('addresses')->andReturn(['198.51.100.53']);
        Http::fake(['*' => Http::response(['success' => false, 'errors' => [['message' => 'secret-token']]], 429)]);
        $provider = new DnsProvider(['driver' => 'cloudflare']);
        $provider->credentials = ['api_token' => 'secret-token'];
        $this->expectException(ReverseDnsFailed::class);
        $this->expectExceptionMessage('Cloudflare API rate limit reached.');
        app(ReverseDnsDrivers::class)->for($provider)->test();
    }

    public function test_provider_token_is_write_only_and_required_on_driver_change(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $this->post('/admin/dns-providers', ['name' => 'CF', 'driver' => 'cloudflare', 'api_token' => 'test-token'])->assertRedirect();
        $provider = DnsProvider::where('name', 'CF')->firstOrFail();
        $this->assertSame('test-token', $provider->credentials['api_token']);
        $this->assertStringNotContainsString('test-token', $provider->getRawOriginal('credentials'));
        $this->get('/admin/dns-providers')->assertOk()->assertDontSee('test-token');
        $this->put('/admin/dns-providers/'.$provider->uuid, ['name' => 'CF', 'driver' => 'cloudflare', 'api_token' => ''])->assertRedirect();
        $this->assertSame('test-token', $provider->fresh()->credentials['api_token']);
    }
}

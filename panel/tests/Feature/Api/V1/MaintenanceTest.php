<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Settings\CustomerMaintenance;
use App\Enums\ApiScope;
use App\Models\BillingSystem;
use App\Models\IdempotencyKey;
use App\Models\User;
use Illuminate\Support\Facades\Route;

final class MaintenanceTest extends ApiTestCase
{
    private const array ALLOWED = [
        'POST servers',
        'DELETE servers/{server}',
        'POST servers/{server}/suspend',
        'POST servers/{server}/unsuspend',
        'POST servers/{server}/package',
        'POST servers/{server}/app-entitlements',
        'DELETE servers/{server}/app-entitlements/{app}',
        'POST servers/{server}/apps/{installation}/cancel',
        'POST servers/{server}/apps/{installation}/runs/{run}/cancel',
    ];

    public function test_every_write_is_explicitly_classified_and_every_customer_operation_is_refused(): void
    {
        $server = $this->provisionedServer();
        $this->freezeSecond();
        $until = now()->addMinutes(3);
        CustomerMaintenance::change(true, 'Network work', $until, User::factory()->create(), null);
        $allowed = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }

            $blocked = in_array('api.customer', $route->gatherMiddleware(), true);
            foreach ($route->methods() as $method) {
                if (in_array($method, ['GET', 'HEAD'], true)) {
                    $this->assertFalse($blocked, $route->uri());

                    continue;
                }

                $operation = $method.' '.substr($route->uri(), 7);
                if (! $blocked) {
                    $allowed[] = $operation;

                    continue;
                }

                $url = str_replace('{server}', $server->uuid, $route->uri());
                $url = preg_replace('/\{[^}]+\}/', 'example', $url);
                $this->api($method, '/'.$url)
                    ->assertServiceUnavailable()
                    ->assertHeader('Retry-After', '180')
                    ->assertExactJson([
                        'message' => 'Maintenance is in progress. Please try again later.',
                        'error' => 'maintenance',
                        'maintenance' => ['message' => 'Network work', 'until' => $until->toIso8601String()],
                    ]);
            }
        }

        $this->assertEqualsCanonicalizing(self::ALLOWED, $allowed);
        $this->assertSame(1, $server->tasks()->count());
    }

    public function test_status_and_server_show_the_same_state_and_expire_without_a_job(): void
    {
        $server = $this->provisionedServer();
        $this->freezeSecond();
        $until = now()->addHours(3);
        CustomerMaintenance::change(true, '<b>Plain text</b>', $until, User::factory()->create(), null);
        $state = ['active' => true, 'message' => '<b>Plain text</b>', 'until' => $until->toIso8601String()];
        $url = "/api/v1/servers/{$server->uuid}";
        $this->api('GET', '/api/v1/status', secret: 'bad-token')->assertUnauthorized()->assertJsonMissingPath('maintenance');
        $this->api('GET', '/api/v1/status')->assertExactJson(['data' => ['maintenance' => $state]]);
        $this->api('GET', $url)->assertJsonPath('data.maintenance', $state);
        $this->api('POST', $url.'/power')->assertHeader('Retry-After', '3600');

        $this->travelTo($until);
        $inactive = ['active' => false, 'message' => null, 'until' => null];
        $this->api('GET', '/api/v1/status')->assertExactJson(['data' => ['maintenance' => $inactive]]);
        $this->api('GET', $url)->assertJsonPath('data.maintenance', $inactive);
        $this->api('POST', $url.'/power', ['action' => 'stop'])->assertAccepted();
    }

    public function test_auth_scope_and_billing_isolation_come_first_then_maintenance_then_idempotency(): void
    {
        $server = $this->provisionedServer();
        $url = "/api/v1/servers/{$server->uuid}/power";
        $user = User::factory()->create();
        CustomerMaintenance::change(true, 'Restricted notice', null, $user, null);
        [, $read] = $this->issueToken([ApiScope::ServersRead]);
        [, $foreign] = $this->issueToken(billingSystem: BillingSystem::factory()->create());
        foreach (['invalid' => 401, $read => 403, $foreign => 404] as $token => $status) {
            $this->api('POST', $url, secret: $token)->assertStatus($status)->assertDontSee('Restricted notice');
        }
        $this->api('POST', '/api/v1/servers/missing/power')->assertNotFound();
        $this->api('POST', $url, headers: ['Idempotency-Key' => 'invalid key'])->assertServiceUnavailable();

        $send = fn () => $this->api('POST', $url, ['action' => 'stop'], headers: ['Idempotency-Key' => 'same-key']);
        $send()->assertServiceUnavailable()->assertHeader('Retry-After', '60');
        $this->assertDatabaseCount(IdempotencyKey::class, 0);
        CustomerMaintenance::change(false, null, null, $user, null);
        $send()->assertAccepted()->assertHeaderMissing('Idempotent-Replayed');
        $send()->assertAccepted()->assertHeader('Idempotent-Replayed', 'true');
        CustomerMaintenance::change(true, null, null, $user, null);
        $send()->assertServiceUnavailable();
    }

    public function test_billing_lifecycle_and_password_retrieval_still_work(): void
    {
        CustomerMaintenance::change(true, null, null, User::factory()->create(), null);
        $created = $this->api('POST', '/api/v1/servers', [
            'external_id' => 'order-1',
            'package' => $this->package->uuid,
            'location' => $this->location->uuid,
            'os_template' => $this->osTemplate->uuid,
            'hostname' => 'web1.example.com',
        ])->assertAccepted();
        $url = '/api/v1/servers/'.$created->json('data.server.id');
        $this->api('GET', $url.'/password')->assertOk();
        $this->api('POST', $url.'/package', ['resources' => ['cpu_cores' => 4]])->assertAccepted();
        $this->api('POST', $url.'/suspend')->assertAccepted();
        $this->api('POST', $url.'/unsuspend')->assertAccepted();
        $this->api('DELETE', $url)->assertAccepted();
    }
}

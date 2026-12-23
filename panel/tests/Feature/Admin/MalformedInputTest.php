<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Backup;
use App\Models\BillingSystem;
use App\Models\IpPool;
use App\Models\Server;
use App\Models\Snapshot;
use Illuminate\Routing\Route as BoundRoute;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

/** Odd values in an address or a form are ignored or refused, never a server error. */
final class MalformedInputTest extends AdminTestCase
{
    private const array KEYS = ['search', 'status', 'cluster', 'location', 'package', 'os_template', 'network_model', 'range', 'scope', 'tab',
        'section', 'server', 'channel', 'target', 'page', 'period', 'days', 'from', 'to', 'tasks_source', 'tasks_status', 'tasks_limit', 'cursor'];

    public function test_no_page_fails_on_arrays_in_its_address(): void
    {
        Http::fake();
        $query = http_build_query(array_fill_keys(self::KEYS, ['x', 'k' => ['y']]));
        $checked = 0;

        foreach ($this->pages() as $page) {
            $status = $this->get("/{$page}?{$query}")->getStatusCode();
            $this->assertLessThan(500, $status, $page);
            $checked++;
        }

        $this->assertGreaterThan(20, $checked);
    }

    public function test_arrays_count_as_not_given(): void
    {
        $server = Server::factory()->create();
        $pool = IpPool::factory()->create();

        $this->get('/admin/servers?status[]=active&search[]=x')->assertOk()
            ->assertInertia(fn ($page) => $page->has('servers.data', 1)->where('servers.data.0.uuid', $server->uuid));
        $this->get('/admin/servers/adopt?cluster[]=x')->assertOk();
        $this->get("/admin/ip-pools/{$pool->uuid}?search[]=x")->assertOk();
        $this->get('/admin/servers/bulk/create?location[]=x&package=p')->assertOk()
            ->assertInertia(fn ($page) => $page->where('initial', ['package' => 'p']));
    }

    #[DataProvider('invalidText')]
    public function test_text_that_is_not_utf8_is_refused(string $query): void
    {
        $this->get('/admin/servers?'.$query)->assertStatus(400);
        $this->getJson('/api/v1/servers?'.$query)->assertStatus(400)->assertJsonStructure(['message']);
        $this->post('/admin/locations', ['name' => "a\xF0\x9F", 'code' => 'a'])->assertStatus(400);
    }

    /** @return array<string, array{string}> */
    public static function invalidText(): array
    {
        return ['value' => ['search=%F0%9F'], 'nested value' => ['a[b][]=%FF'], 'key' => ['a[%FF]=1']];
    }

    public function test_utf8_text_passes(): void
    {
        $this->get('/admin/servers?search='.rawurlencode('Sunucu ğüşiöç 💩'))->assertOk();
    }

    public function test_arrays_in_forms_are_validation_errors(): void
    {
        $this->post('/admin/operating-systems', ['name' => ['x'], 'kernel_family' => 'linux'])->assertSessionHasErrors('name');
        $this->post('/admin/locations', ['name' => 'A', 'code' => ['x'], 'hostname_template' => ['y']])->assertSessionHasErrors(['code', 'hostname_template']);
        $this->withSession(['auth.password_confirmed_at' => now()->unix()])
            ->put('/admin/settings/connections/s3', ['endpoint' => ['x']])->assertSessionHasErrors('endpoint');
    }

    public function test_values_read_before_or_beside_the_rules_are_refused_too(): void
    {
        $this->post('/admin/servers', ['billing_system' => ['x']])->assertSessionHasErrors('billing_system');
        $this->post('/admin/servers/adopt', ['billing_system' => ['x']])->assertSessionHasErrors('billing_system');

        $token = ['name' => 'WHMCS', 'scopes' => ['servers:read'], 'expires_at' => 1.5e300];
        $this->postJson('/admin/billing-systems/'.BillingSystem::factory()->create()->uuid.'/tokens', $token)->assertJsonValidationErrors('expires_at');
    }

    public function test_panel_settings_refuse_odd_values(): void
    {
        $this->putJson('/admin/settings/security', ['panel_networks' => "192.0.2.1\0", 'protected_networks' => "192.0.2.0\0/24"])
            ->assertJsonValidationErrors(['panel_networks', 'protected_networks']);
        $this->putJson('/admin/settings/servers', ['min_vmid' => 1.5e300])->assertJsonValidationErrors('min_vmid');
    }

    public function test_a_list_never_confirms_a_restore_or_a_rollback(): void
    {
        $server = Server::factory()->create();
        $backup = (new Backup)->forceFill(['server_id' => $server->id, 'cluster_id' => $server->cluster_id, 'node_id' => $server->node_id, 'storage' => 'local', 'volume' => 'local:backup/x', 'vmid' => $server->vmid, 'kind' => 'manual', 'label' => 'x', 'disk_mib' => 1024, 'hostname' => $server->hostname]);
        $backup->save();
        $snapshot = (new Snapshot)->forceFill(['server_id' => $server->id, 'name' => 'pm-x', 'label' => 'x']);
        $snapshot->save();

        foreach (["backups/{$backup->uuid}/restore", "snapshots/{$snapshot->uuid}/rollback"] as $path) {
            $this->post("/admin/servers/{$server->uuid}/{$path}", ['confirm_hostname' => [$server->hostname]])->assertSessionHasErrors('confirm_hostname');
        }
    }

    /** @return list<string> */
    private function pages(): array
    {
        return array_values(collect(Route::getRoutes()->getRoutes())
            ->filter(fn (BoundRoute $route): bool => in_array('GET', $route->methods(), true)
                && str_starts_with((string) $route->getName(), 'admin.') && $route->parameterNames() === [])
            ->map(fn (BoundRoute $route): string => $route->uri())->unique()->all());
    }
}

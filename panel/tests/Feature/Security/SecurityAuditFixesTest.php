<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Domain\Access\AccessScope;
use App\Domain\Extensions\ModuleFeed;
use App\Domain\Infrastructure\OsIcons;
use App\Domain\Migration\AdoptServer;
use App\Domain\Servers\ConsoleSessions;
use App\Enums\NetworkModel;
use App\Enums\OsPlatform;
use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Http\Controllers\OsIconController;
use App\Http\ErrorPages;
use App\Models\Cluster;
use App\Models\Location;
use App\Models\Node;
use App\Models\OsTemplate;
use App\Models\PanelBackup;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxConnection;
use App\Support\Network\OutboundTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Regression tests for the repository-wide security audit findings.
 */
class SecurityAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private function scopedAdmin(Node $allowedNode, ?Role $role = null): User
    {
        $user = User::factory()->withTwoFactor()->create([
            'role_id' => ($role ?? Role::named('System administrator'))->id,
            'scope_all' => false,
        ]);

        DB::table('user_scopes')->insert([
            'user_id' => $user->id,
            'scope_type' => AccessScope::NODE,
            'scope_id' => $allowedNode->id,
            'effect' => AccessScope::INCLUDE,
        ]);

        return $user;
    }

    public function test_bulk_termination_refuses_servers_outside_admin_scope(): void
    {
        $location = Location::factory()->create();
        $cluster = Cluster::factory()->create(['location_id' => $location->id]);
        $inNode = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve-in']);
        $outNode = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve-out']);
        $outServer = Server::factory()->create([
            'node_id' => $outNode->id,
            'cluster_id' => $cluster->id,
            'status' => ServerStatus::Active,
            'hostname' => 'secret-out.example.com',
        ]);

        $admin = $this->scopedAdmin($inNode);

        $response = $this->actingAs($admin)->post(route('admin.servers.bulk-terminate'), [
            'servers' => [$outServer->uuid],
            'confirmation' => 'I CONFIRM',
        ]);

        $response->assertRedirect();
        $results = session('inertia.flash_data.bulkTermination');
        $this->assertIsArray($results);
        $this->assertCount(1, $results);
        $this->assertNull($results[0]['task']);
        $this->assertNull($results[0]['hostname']);
        $this->assertSame('Server not found.', $results[0]['reason']);
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_console_heartbeat_rejects_disabled_rescoped_or_revoked_admins(): void
    {
        $location = Location::factory()->create();
        $cluster = Cluster::factory()->create(['location_id' => $location->id]);
        $nodeA = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve-a']);
        $nodeB = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve-b']);
        $server = Server::factory()->create([
            'node_id' => $nodeA->id,
            'cluster_id' => $cluster->id,
            'status' => ServerStatus::Active,
        ]);

        $admin = $this->scopedAdmin($nodeA);
        $sessions = app(ConsoleSessions::class);
        $sessionToken = 'test-console-session-token';

        Cache::put('console:session:'.hash('sha256', $sessionToken), [
            'server_id' => $server->id,
            'user_id' => $admin->id,
            'session_epoch' => (int) $admin->session_epoch,
        ], now()->addMinutes(10));
        Cache::put('console:server:'.$server->id, $sessionToken, now()->addMinutes(10));

        $this->assertTrue($sessions->isActive($sessionToken));

        // 1. Disabling the admin must immediately end the console session.
        $admin->forceFill(['disabled_at' => now()])->save();
        $this->assertFalse($sessions->isActive($sessionToken));
        $admin->forceFill(['disabled_at' => null])->save();
        $this->assertTrue($sessions->isActive($sessionToken));

        // 2. Bumping session_epoch (forced session revocation) must end it.
        $admin->forceFill(['session_epoch' => (int) $admin->session_epoch + 1])->save();
        $this->assertFalse($sessions->isActive($sessionToken));
        $admin->forceFill(['session_epoch' => (int) $admin->session_epoch - 1])->save();
        $this->assertTrue($sessions->isActive($sessionToken));

        // 3. Removing the server's node from AccessScope must end it.
        DB::table('user_scopes')->where('user_id', $admin->id)->update(['scope_id' => $nodeB->id]);
        $this->assertFalse($sessions->isActive($sessionToken));
        DB::table('user_scopes')->where('user_id', $admin->id)->update(['scope_id' => $nodeA->id]);
        $this->assertTrue($sessions->isActive($sessionToken));

        // 4. Revoking the console permission must end it.
        $viewerRole = Role::factory()->create(['name' => 'No Console', 'permissions' => [Permission::ServersView->value]]);
        $admin->forceFill(['role_id' => $viewerRole->id])->save();
        $this->assertFalse($sessions->isActive($sessionToken));
    }

    public function test_panel_backup_rejects_traversal_and_sql_filenames(): void
    {
        $valid = new PanelBackup;
        $valid->file = 'panel-2027-01-01.pmxbackup';
        $this->assertTrue(PanelBackup::isValidFile($valid->file));
        $this->assertNotNull($valid->path());

        foreach ([
            '../../../../tmp/evil.sql',
            '../other.pmxbackup',
            'sub/file.pmxbackup',
            'backup.sql',
            'bad..name.pmxbackup',
            '',
            null,
        ] as $bad) {
            $this->assertFalse(PanelBackup::isValidFile($bad), 'Expected invalid backup file: '.var_export($bad, true));
            $backup = new PanelBackup;
            $backup->file = $bad;
            $this->assertNull($backup->path());
            $this->assertFalse($backup->hasFile());
        }
    }

    public function test_adoption_enforces_node_level_access_scope_within_cluster(): void
    {
        $location = Location::factory()->create();
        $cluster = Cluster::factory()->create([
            'location_id' => $location->id,
            'hosts' => ['pve.example.test'],
        ]);
        $inNode = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve-in']);
        Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve-out']);

        Http::fake([
            'https://pve.example.test:8006/api2/json/cluster/resources*' => Http::response([
                'data' => [
                    ['type' => 'qemu', 'vmid' => 101, 'node' => 'pve-in', 'name' => 'allowed-vm', 'status' => 'running', 'template' => 0],
                    ['type' => 'qemu', 'vmid' => 102, 'node' => 'pve-out', 'name' => 'forbidden-vm', 'status' => 'running', 'template' => 0],
                ],
            ]),
        ]);

        $admin = $this->scopedAdmin($inNode);
        $adopt = app(AdoptServer::class);

        $candidates = AccessScope::using(AccessScope::for($admin), fn () => $adopt->candidates($cluster));
        $this->assertSame([101], array_map(fn ($vm) => $vm->vmid, $candidates));

        $this->expectException(ProvisioningException::class);
        AccessScope::using(
            AccessScope::for($admin),
            fn () => $adopt->adopt($cluster, 102, null, NetworkModel::Bridged, []),
        );
    }

    public function test_proxmox_client_does_not_follow_redirects(): void
    {
        Http::fake([
            'https://pve.example.test:8006/api2/json/version' => Http::response('', 302, [
                'Location' => 'http://169.254.169.254/latest/meta-data/',
            ]),
            'http://169.254.169.254/*' => Http::response(['secret' => 'metadata'], 200),
        ]);

        $connection = new ProxmoxConnection(['pve.example.test'], 8006, 'panel@pve!test', 'secret', true);
        $client = new ProxmoxClient($connection, app(Factory::class));

        try {
            $client->get('/version');
        } catch (\Throwable) {
            // Expected failure on 302 non-2xx response.
        }

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '169.254.169.254'));
    }

    public function test_module_feed_rejects_leading_or_trailing_hyphen_host_labels(): void
    {
        $this->assertFalse(ModuleFeed::valid('https://-V.example.com/feed.json'));
        $this->assertFalse(ModuleFeed::valid('https://bad-.example.com/feed.json'));
        $this->assertTrue(ModuleFeed::valid('https://feeds.example-host.com/v1/feed.json'));
    }

    public function test_outbound_target_blocks_azure_wireserver_and_ipv4_mapped_loopback(): void
    {
        $this->assertTrue(OutboundTarget::isForbiddenIp('168.63.129.16'));
        $this->assertTrue(OutboundTarget::isForbiddenIp('::ffff:127.0.0.1'));
        $this->assertTrue(OutboundTarget::isForbiddenIp('::ffff:168.63.129.16'));
        $this->assertFalse(OutboundTarget::isForbiddenIp('10.0.0.5'));
    }

    public function test_os_icons_validates_https_scheme_on_read_and_controller_guards_filename(): void
    {
        $template = OsTemplate::factory()->make([
            'distribution' => 'custom-os',
            'platform' => OsPlatform::Linux,
            'icon_source' => 'url',
            'icon_value' => 'javascript:alert(1)',
        ]);
        $this->assertNull(OsIcons::forTemplate($template)['url']);

        $httpTemplate = OsTemplate::factory()->make([
            'distribution' => 'custom-os',
            'platform' => OsPlatform::Linux,
            'icon_source' => 'url',
            'icon_value' => 'http://example.com/icon.png',
        ]);
        $this->assertNull(OsIcons::forTemplate($httpTemplate)['url']);

        $httpsTemplate = OsTemplate::factory()->make([
            'distribution' => 'custom-os',
            'platform' => OsPlatform::Linux,
            'icon_source' => 'url',
            'icon_value' => 'https://example.com/icon.png',
        ]);
        $this->assertSame('https://example.com/icon.png', OsIcons::forTemplate($httpsTemplate)['url']);

        $controller = new OsIconController;
        try {
            $controller('../secret.svg');
            $this->fail('Expected 404 for invalid filename.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
    }

    public function test_placement_group_request_does_not_leak_out_of_scope_node_existence(): void
    {
        $location = Location::factory()->create();
        $cluster = Cluster::factory()->create(['location_id' => $location->id]);
        $inNode = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve-in']);
        $outNode = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve-out']);
        $admin = $this->scopedAdmin($inNode);

        $outOfScope = $this->actingAs($admin)->post(route('admin.placement-groups.store'), [
            'name' => 'PG Out',
            'location' => $location->uuid,
            'node_ids' => [$outNode->id],
            'storage_ids' => [],
        ]);
        $outOfScope->assertSessionHasErrors('node_ids');
        $outOfScopeErrors = session('errors')?->get('node_ids');

        $missing = $this->actingAs($admin)->post(route('admin.placement-groups.store'), [
            'name' => 'PG Missing',
            'location' => $location->uuid,
            'node_ids' => [999999],
            'storage_ids' => [],
        ]);
        $missing->assertSessionHasErrors('node_ids');
        $missingErrors = session('errors')?->get('node_ids');

        $this->assertSame($outOfScopeErrors, $missingErrors);
    }

    public function test_error_pages_rejects_backslash_and_userinfo_referer(): void
    {
        $method = new \ReflectionMethod(ErrorPages::class, 'backTarget');
        $method->setAccessible(true);

        $home = url('/');
        foreach ([
            'https://evil.example\\@localhost/admin',
            'https://evil.example@localhost/admin',
            'http://user:pass@localhost/admin',
        ] as $referer) {
            $request = \Illuminate\Http\Request::create('http://localhost/admin/test', 'POST');
            $request->headers->set('referer', $referer);
            $this->assertSame($home, $method->invoke(null, $request), "Failed rejecting referer: {$referer}");
        }
    }
}

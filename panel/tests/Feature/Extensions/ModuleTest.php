<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Domain\Extensions\DeviceReader;
use App\Domain\Extensions\Extensions;
use App\Domain\Extensions\ModuleFeed;
use App\Domain\Extensions\ModuleFiles;
use App\Domain\Extensions\Modules;
use App\Domain\Extensions\ModuleStore;
use App\Domain\Settings\PanelSettings;
use App\Enums\ApiScope;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Http\ErrorPages;
use App\Jobs\ConfigureModule;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\BillingSystem;
use App\Models\Extension;
use App\Models\ExtensionPublisher;
use App\Models\ModuleValue;
use App\Models\Role;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use Inertia\Testing\AssertableInertia as Assert;

class ModuleTest extends ExtensionTestCase
{
    public function test_the_scaffold_runs_offline_and_never_overwrites_an_existing_directory(): void
    {
        $dir = $this->work.'/starter';
        $this->artisan("modules:make hello-world example $dir")->assertSuccessful();
        $this->artisan("modules:make hello-world example $dir")->assertFailed();
        $this->artisan("extensions:check $dir")->assertSuccessful();
        $this->artisan("modules:test $dir /hello")->assertSuccessful();
        $this->artisan("modules:test $dir /hello --status=403")->assertFailed();
        $this->artisan("modules:test $dir /unknown")->assertFailed();
    }

    public function test_management_route_can_be_tested_with_an_offline_body(): void
    {
        $this->module(automation: true);
        $file = $this->work.'/request.json';
        File::put($file, '{"event":"configured"}');
        $this->artisan('modules:test', ['directory' => $this->work.'/source', 'path' => '/setup', '--method' => 'POST', '--body' => $file, '--status' => '204'])->assertSuccessful();
        $this->artisan('modules:test', ['directory' => $this->work.'/source', 'path' => '/setup', '--method' => 'GET'])->assertFailed();
    }

    private const string BASE = '/admin/modules/sample-sensors';

    private const string API = self::BASE.'/-/api';

    private const string FRAME = self::BASE.'/-/frame/report';

    private const array PERMISSIONS = ['servers.view', 'nodes.view', 'clusters.view', 'locations.view'];

    /** @param list<string> $permissions */
    private function module(array $permissions = self::PERMISSIONS, string $version = '1.0.0', bool $automation = false, bool $placed = false, bool $typed = false, bool $events = false): UploadedFile
    {
        $dir = $this->work.'/source';
        $manifest = json_decode(File::get($dir.'/extension.json'), true);
        unset($manifest['connection'], $manifest['requests'], $manifest['settings']);
        File::put($dir.'/extension.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        File::ensureDirectoryExists($dir.'/ui');
        File::put($dir.'/ui/app.js', 'export default 1');
        File::put($dir.'/ui/app.css', 'p { color: green }');
        File::put($dir.'/src/Extension.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Example\Sensors;

            use Proxmotion\Extension\{ModuleExtension, ModuleRequest, ModuleResponse, Panel};

            final class Extension implements ModuleExtension
            {
                public function handle(Panel $panel, ModuleRequest $request): ModuleResponse
                {
                    $id = $request->params['id'] ?? '';
                    if ($request->name === 'setup') {
                        return new ModuleResponse(null, $request->body['event'] === 'configured' ? 204 : 422);
                    }
                    if ($request->name === 'refresh') {
                        $panel->store->put('card', $panel->feed('notice')['text']);

                        return new ModuleResponse(null, 204);
                    }
                    if ($id === 'migrate') {
                        $ok = $panel->store->migrate(0, ['first' => 1,'second' => 2]);
                        return new ModuleResponse([$ok,$panel->store->version(),$panel->store->get('first'),$panel->store->list()]);
                    }
                    if ($request->name === 'save') {
                        $panel->store->put($id, $request->body['value']);

                        return new ModuleResponse($panel->store->list(), 201);
                    }
                    if ($request->name === 'delete') {
                        $panel->store->delete($id);

                        return new ModuleResponse(null, 204);
                    }
                    if ($request->name === 'events') {
                        return new ModuleResponse($panel->events($id));
                    }
                    if ($request->name === 'notice') {
                        return new ModuleResponse($panel->notice($id));
                    }
                    if ($request->name === 'server') {
                        return new ModuleResponse($panel->server($id));
                    }
                    if ($id === 'crash') {
                        throw new \RuntimeException('hidden-crash-message');
                    }
                    if ($id === 'slow') {
                        while (true) {}
                    }
                    if ($id === 'calls') {
                        for ($i = 0; $i < 101; $i++) {
                            $panel->user();
                        }
                    }
                    if ($id === 'include') {
                        require __DIR__.'/../ui/app.js';
                    }
                    if ($id === 'key') {
                        $panel->store->put(str_repeat('a', 101), 1);
                    }
                    if ($id === 'write') {
                        $panel->store->put('denied', 1);
                    }

                    return new ModuleResponse(match ($id) {
                        'user' => $panel->user(),
                        'shapes' => [(object) [], (object) ['first', 'second'], []],
                        'inventory' => [$panel->servers(), $panel->nodes(), $panel->clusters(), $panel->locations()],
                        'servers' => $panel->servers(['status' => 'active']),
                        'big' => str_repeat('x', 2097153),
                        default => $panel->store->get($id),
                    });
                }
            }
            PHP);

        return $this->package(['version' => $version, 'api' => '1.1', 'module' => [
            ...($automation ? ['onConfigure' => 'setup', 'schedule' => 'refresh', 'widget' => 'card', 'feeds' => ['notice' => 'https://example.org/news.json']] : []),
            ...($events ? ['events' => ['task.finished'], 'notices' => ['attention', 'recovered']] : []),
            'permissions' => $permissions,
            'routes' => [
                ...($automation ? [['name' => 'setup', 'method' => 'POST', 'path' => '/setup', 'manage' => true], ['name' => 'refresh', 'method' => 'POST', 'path' => '/refresh', 'manage' => true]] : []),
                ['name' => 'events', 'method' => 'GET', 'path' => '/events/{id}'],
                ['name' => 'notice', 'method' => 'POST', 'path' => '/notice/{id}', 'manage' => true],
                ['name' => 'read', 'method' => 'GET', 'path' => '/read/{id}'],
                [...($placed ? ['billing' => true] : []), 'name' => 'server', 'method' => 'GET', 'path' => '/server/{id}'],
                ['name' => 'manage', 'method' => 'GET', 'path' => '/manage/{id}', 'manage' => true],
                [...($typed ? ['input' => ['value' => 'string'], 'requires' => ['nodes.view']] : []), 'name' => 'save', 'method' => 'POST', 'path' => '/notes/{id}', 'manage' => true],
                ['name' => 'delete', 'method' => 'DELETE', 'path' => '/notes/{id}', 'manage' => true],
            ],
            'pages' => [
                ['key' => 'report', 'path' => '/', 'title' => ['en' => 'Report', 'tr' => 'Rapor'], 'entry' => 'ui/app.js', 'style' => 'ui/app.css', 'nav' => true],
                [...($placed ? ['placement' => 'server'] : []), 'key' => 'more', 'path' => '/other/details', 'title' => ['en' => 'Details'], 'entry' => 'ui/app.js'],
            ],
        ]]);
    }

    public function test_migrations_are_private_atomic_additive_and_require_write_access(): void
    {
        $this->install($this->module());
        $this->getJson(self::API.'/read/migrate')->assertForbidden();
        $this->postJson(self::API.'/notes/first', ['value' => 9])->assertJsonPath('status', 201);
        $this->postJson(self::API.'/notes/migrate')->assertJsonPath('data', [true, 1, 9, ['first', 'second']]);
        $this->postJson(self::API.'/notes/migrate')->assertJsonPath('data', [false, 1, 9, ['first', 'second']]);
        $this->signIn(User::factory()->withTwoFactor()->withPermissions(['modules.use', 'modules.act'])->create());
        $this->postJson(self::API.'/notes/migrate')->assertJsonPath('data', [true, 1, 1, ['first', 'second']]);
    }

    public function test_context_links_check_scope_again_on_open(): void
    {
        $this->install($this->module(placed: true));
        $visible = Server::factory()->create();
        $other = Server::factory()->create();
        $this->put(self::URL.'/sample-sensors/scope', ['nodes' => [$visible->node_id]])->assertRedirect();
        $links = app(Modules::class)->links(auth()->user(), $visible);
        $this->assertCount(1, $links);
        $this->assertSame([], app(Modules::class)->links(auth()->user(), $other));
        $this->get($links[0]['href'])->assertInertia(fn (Assert $page) => $page->where('page.resource.uuid', $visible->uuid));
        $this->get(self::BASE.'/other/details?resource='.$other->uuid)->assertNotFound();
        $this->put(self::URL.'/sample-sensors/scope', ['nodes' => []])->assertRedirect();
        $this->get($links[0]['href'])->assertNotFound();
    }

    public function test_billing_reports_require_both_scopes_ownership_and_an_approved_node(): void
    {
        $extension = $this->install($this->module(placed: true));
        $billing = BillingSystem::factory()->create();
        $server = Server::factory()->create(['billing_system_id' => $billing->id]);
        $url = '/api/v1/modules/sample-sensors/server/servers/'.$server->uuid;
        [, $secret] = ApiToken::issue($billing, 'module', [ApiScope::ModulesRead, ApiScope::ServersRead]);
        $this->withToken($secret)->getJson($url)->assertNotFound();
        $this->put(self::URL.'/sample-sensors/scope', ['nodes' => [$server->node_id], 'billing' => true, 'digest' => $extension->currentVersion->digest])->assertRedirect();
        foreach ([ApiScope::ServersRead, ApiScope::ModulesRead] as $only) {
            [, $partial] = ApiToken::issue($billing, 'limited', [$only]);
            $this->withToken($partial)->getJson($url)->assertForbidden();
        }
        [, $foreign] = ApiToken::issue(BillingSystem::factory()->create(), 'foreign', [ApiScope::ModulesRead, ApiScope::ServersRead]);
        $this->withToken($foreign)->getJson($url)->assertNotFound();
        $this->withToken($secret)->getJson($url)->assertOk()->assertJsonPath('data.uuid', $server->uuid)->assertJsonMissingPath('data.vmid');
        $this->withToken($secret)->getJson(str_replace('/server/', '/read/', $url))->assertNotFound();
    }

    public function test_role_selection_also_restricts_owners_and_existing_asset_tokens(): void
    {
        $extension = $this->install($this->module());
        $asset = $this->asset($extension);
        $this->put(self::URL.'/sample-sensors/scope', ['nodes' => [], 'roles' => [], 'digest' => $extension->currentVersion->digest])->assertRedirect();
        $this->get(self::BASE)->assertForbidden();
        $this->get(self::FRAME)->assertForbidden();
        $this->getJson(self::API.'/read/inventory')->assertForbidden();
        $this->get($asset)->assertNotFound();
        $this->assertSame([], app(Modules::class)->menu(auth()->user()));
    }

    public function test_setup_hook_requires_one_time_approval_and_a_fresh_grant(): void
    {
        $extension = $this->install($this->module(automation: true));
        Queue::fake();
        $url = self::URL.'/sample-sensors/scope';
        $grant = ['nodes' => [], 'configure' => true, 'digest' => $extension->currentVersion->digest];
        $this->put($url, $grant)->assertRedirect();
        Queue::assertPushed(ConfigureModule::class, 1);
        $first = Queue::pushed(ConfigureModule::class)->first();
        $this->put($url, $grant)->assertRedirect();
        app()->call([$first, 'handle']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'module.configured']);
        $next = Queue::pushed(ConfigureModule::class)->last();
        app()->call([$next, 'handle']);
        app()->call([$next, 'handle']);
        $this->assertSame(1, AuditLog::query()->where('action', 'module.configured')->where('result', 'succeeded')->count());
    }

    private function asset(Extension $extension): string
    {
        return route('module-files', [ModuleFiles::token($extension, auth()->user()), 'ui/app.js'], false);
    }

    public function test_the_bridge_can_distinguish_expiry_from_denied_access(): void
    {
        $request = Request::create(self::API.'/notes/example', 'POST');
        $request->setRouteResolver(fn () => (new Route('POST', '/', []))->name('admin.modules.call'));
        $response = ErrorPages::respond(response('', 419), new TokenMismatchException, $request);
        $this->assertSame(419, $response->getStatusCode());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_json_objects_and_lists_keep_their_shape_in_module_responses(): void
    {
        $this->install($this->module());
        $this->getJson(self::API.'/read/shapes')->assertOk()
            ->assertSee('[{},{"0":"first","1":"second"},[]]', false);
    }

    public function test_the_built_in_roles_and_menu_query_count(): void
    {
        foreach (Role::query()->where('is_system', true)->get() as $role) {
            $allowed = in_array($role->name, ['Owner', 'System administrator'], true);
            foreach (['modules.use', 'modules.act'] as $permission) {
                $this->assertSame($allowed, in_array($permission, array_column($role->grants(), 'value'), true));
            }
        }
        $this->install($this->module());
        $queries = function (int $count): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertCount($count, app(Modules::class)->menu());
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $one = $queries(1);
        $this->install($this->package(['id' => 'another-module']));
        $this->install($this->package(['id' => 'third-module']));
        $this->assertSame($one, $queries(3));
    }

    public function test_pages_and_menu_are_translated_and_have_no_device_form(): void
    {
        $this->install($this->module());
        $this->get(self::URL.'/sample-sensors')->assertInertia(fn (Assert $page) => $page->where('form', null));
        $this->post(self::URL.'/sample-sensors/devices')->assertStatus(409);
        $this->assertSame(0, app(DeviceReader::class)->collect());
        $user = $this->signIn(User::factory()->withTwoFactor()->withPermissions(['modules.use'])->create(['locale' => 'tr']));
        $this->get(self::BASE)->assertInertia(fn (Assert $page) => $page->component('admin/modules/Show', false)
            ->where('base', self::BASE)->where('api', self::API)->where('frame', self::FRAME)
            ->where('page.title', 'Rapor')->where('pages.0.current', true)->has('pages', 1)
            ->where('modules.0.pages.0.href', self::BASE)->where('modules.0.pages.0.title', 'Rapor')
            ->where('user.name', $user->name)->where('user.act', false));
        $this->get(self::BASE.'/other/details')->assertInertia(fn (Assert $page) => $page->where('page.title', 'Details')->where('pages.0.current', false));
        $this->signIn($this->manager());
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('modules', []));
        foreach ([self::BASE, self::FRAME, self::API.'/read/user'] as $address) {
            $this->getJson($address)->assertForbidden();
        }
    }

    public function test_the_example_in_the_documentation_works(): void
    {
        $example = dirname(base_path()).'/docs/examples/server-summary';
        if (! is_dir($example)) {
            $this->markTestSkipped('Only panel/ is here.');
        }
        File::deleteDirectory($this->work.'/source');
        File::copyDirectory($example, $this->work.'/source');
        config(['proxmotion.version' => '1.1.0']);
        $extension = $this->install($this->package());
        $nodes = Server::factory()->count(51)->create()->pluck('node_id')->unique()->values()->all();
        $this->put(self::URL.'/'.$extension->key.'/scope', ['nodes' => $nodes])->assertRedirect();
        $base = '/admin/modules/server-summary';
        $this->get($base)->assertInertia(fn (Assert $page) => $page->where('page.title', 'Summary'));
        $this->putJson($base.'/-/api/note', ['note' => 'Hello'])->assertOk()->assertJsonPath('status', 200);
        $this->putJson($base.'/-/api/note', ['note' => 1])->assertOk()->assertJsonPath('status', 422);
        $data = $this->getJson($base.'/-/api/summary')->assertOk()->json('data');
        $this->assertSame([51, true, 'Hello'], [array_sum($data['states']), $data['complete'], $data['note']]);
    }

    public function test_the_user_and_the_manifest_must_both_grant_access(): void
    {
        $this->install($this->module(['nodes.view']));
        $this->getJson(self::API.'/read/servers')->assertForbidden();
        $this->signIn(User::factory()->withTwoFactor()->withPermissions(['modules.use', 'servers.view'])->create());
        $this->getJson(self::API.'/read/user')->assertOk()->assertJsonPath('data.permissions', []);
        $this->getJson(self::API.'/read/servers')->assertForbidden();
        $this->getJson(self::API.'/manage/user')->assertForbidden();
        $this->postJson(self::API.'/notes/name', ['value' => 2])->assertForbidden();
        $this->deleteJson(self::API.'/notes/name')->assertForbidden();
        $this->assertDatabaseCount('module_values', 0);
    }

    private function runHourly(): void
    {
        $command = $this->artisan('modules:hourly');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful();
    }

    public function test_an_update_requires_new_automation_approval(): void
    {
        $extension = $this->install($this->module(automation: true));
        $scope = self::URL.'/sample-sensors/scope';
        $settings = ['digest' => $extension->currentVersion?->digest, 'schedule' => true,
            'nodes' => [], 'feeds' => ['https://example.org/news.json']];
        $this->put($scope, $settings)->assertRedirect();
        $this->post(self::URL, $this->update($this->module(version: '1.0.1', automation: true)))->assertSessionHasNoErrors();
        $this->assertNull($extension->refresh()->module_scheduler_id);
        $this->assertNull($extension->module_feeds);
        $this->putJson($scope, $settings)->assertStatus(409);
    }

    public function test_feeds_and_hourly_routes_need_explicit_version_approval_and_only_publish_private_text(): void
    {
        $extension = $this->install($this->module(automation: true));
        $url = 'https://example.org/news.json';
        Process::fake(['*' => Process::result(output: '93.184.216.34 STREAM example.org')]);
        Http::fake([$url => Http::response(['text' => 'Ready'])]);
        $scope = self::URL.'/sample-sensors/scope';
        $this->postJson(self::API.'/refresh')->assertForbidden();
        $this->runHourly();
        Http::assertNothingSent();
        $settings = ['schedule' => true, 'nodes' => [], 'feeds' => [$url]];
        $this->putJson($scope, $settings)->assertStatus(409);
        $settings['digest'] = $extension->currentVersion?->digest;
        $this->putJson($scope, ['feeds' => ['https://example.org/other']] + $settings)->assertUnprocessable();
        $this->put($scope, $settings)->assertRedirect();
        $this->runHourly();
        $this->runHourly();
        Http::assertSentCount(1);
        $owner = auth()->user();
        $this->assertInstanceOf(User::class, $owner);
        $this->assertSame('Ready', app(Modules::class)->widgets($owner)[0]['text']);
        $this->assertSame([], app(Modules::class)->widgets(User::factory()->withTwoFactor()->create()));
        $this->assertDatabaseHas('audit_logs', ['action' => 'module.scheduled', 'result' => 'succeeded']);
        $this->put($scope, ['nodes' => []])->assertRedirect();
        $this->postJson(self::API.'/refresh')->assertForbidden();
        $this->assertNull($extension->refresh()->module_scheduler_id);
    }

    public function test_public_feeds_require_fixed_https_paths_and_public_dns_answers(): void
    {
        foreach (['http://example.org/a', 'https://example.org/a?b=c', 'https://example.org:8080/a', 'https://example.org@other.org/a'] as $url) {
            $this->assertFalse(ModuleFeed::valid($url));
        }
        Process::fake(['*' => Process::result(output: '192.0.2.1 STREAM example.org')]);
        Http::fake();
        try {
            ModuleFeed::read('https://example.org/news.json');
            $this->fail('A reserved address must not receive a request.');
        } catch (\RuntimeException) {
            Http::assertNothingSent();
        }
    }

    public function test_even_owners_only_see_approved_nodes_and_their_parents(): void
    {
        $this->install($this->module());
        $visible = Server::factory()->create();
        $other = Server::factory()->create();
        $url = self::URL.'/sample-sensors/scope';
        $this->getJson(self::API.'/read/inventory')->assertJsonPath('data', [[], [], [], []]);
        $this->put($url, ['nodes' => [$visible->node_id]])->assertRedirect();
        $this->getJson(self::API.'/server/'.$other->uuid)->assertJsonPath('data', null);
        $response = $this->getJson(self::API.'/read/inventory')->assertOk();
        foreach ([$visible, $visible->node, $visible->cluster, $visible->location] as $i => $record) {
            $response->assertJsonCount(1, "data.{$i}")->assertJsonPath("data.{$i}.0.uuid", $record->uuid);
        }
        $this->put($url, ['nodes' => []])->assertRedirect();
        $this->getJson(self::API.'/server/'.$visible->uuid)->assertJsonPath('data', null);
        $this->signIn($this->manager());
        $this->put($url, ['nodes' => [$other->node_id]])->assertForbidden();
    }

    public function test_events_are_declared_and_scoped_without_task_inputs_and_notices_are_bounded(): void
    {
        $this->install($this->module(events: true));
        $visible = Server::factory()->create();
        $other = Server::factory()->create();
        $this->put(self::URL.'/sample-sensors/scope', ['nodes' => [$visible->node_id]])->assertRedirect();
        foreach ([$visible, $other] as $server) {
            (new Task)->forceFill([
                'server_id' => $server->id, 'node_id' => $server->node_id, 'type' => TaskType::Create, 'status' => TaskStatus::Succeeded,
                'steps' => [], 'input' => ['hidden' => 'private-task-input'], 'finished_at' => now(),
            ])->save();
        }

        $this->getJson(self::API.'/events/'.$visible->uuid)->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'succeeded')->assertDontSee('private-task-input');
        $this->getJson(self::API.'/events/'.$other->uuid)->assertNotFound();
        $this->postJson(self::API.'/notice/attention')->assertJsonPath('data', true);
        $this->postJson(self::API.'/notice/recovered')->assertJsonPath('data', false);
        $this->postJson(self::API.'/notice/arbitrary')->assertForbidden();
        $this->assertDatabaseCount('module_values', 0);
        $this->assertSame(1, AuditLog::where('action', 'module.notice.attention')->count());
        $this->put(self::URL.'/sample-sensors/scope', ['nodes' => []])->assertRedirect();
        $this->getJson(self::API.'/events/'.$visible->uuid)->assertNotFound();
    }

    public function test_private_keys_never_cross_users_or_inherit_shared_values(): void
    {
        $extension = $this->install($this->module());
        $first = auth()->user();
        $this->assertInstanceOf(User::class, $first);
        DB::table('module_values')->insert(['extension_id' => $extension->id, 'key' => 'old', 'key_hash' => hash('sha256', 'old'), 'value' => '1', 'bytes' => 1]);
        $this->getJson(self::API.'/read/old')->assertJsonPath('data', null);
        $this->postJson(self::API.'/notes/name', ['value' => 'first'])->assertJsonPath('data', ['name']);
        $this->signIn(User::factory()->withTwoFactor()->create());
        $this->getJson(self::API.'/read/name')->assertJsonPath('data', null);
        $this->postJson(self::API.'/notes/name', ['value' => 'second'])->assertJsonPath('data', ['name']);
        $this->deleteJson(self::API.'/notes/name')->assertOk();
        $this->signIn($first);
        $this->getJson(self::API.'/read/name')->assertJsonPath('data', 'first');
    }

    public function test_only_named_fields_in_the_users_scope_leave_the_panel(): void
    {
        $this->install($this->module());
        $visible = Server::factory()->create(['external_id' => 'billing-secret', 'external_client_id' => 'client-secret']);
        $other = Server::factory()->create();
        $this->put(self::URL.'/sample-sensors/scope', ['nodes' => [$visible->node_id, $other->node_id]])->assertRedirect();
        $user = $this->signIn(User::factory()->withTwoFactor()->withPermissions(['modules.use', ...self::PERMISSIONS])->create(['scope_all' => false]));
        DB::table('user_scopes')->insert(['user_id' => $user->id, 'scope_type' => 'node', 'scope_id' => $visible->node_id, 'effect' => 'include']);
        $this->getJson(self::API.'/server/'.$other->uuid)->assertExactJson(['status' => 200, 'data' => null]);
        $this->getJson(self::API.'/server/'.$visible->uuid)->assertJsonPath('data.uuid', $visible->uuid);
        $response = $this->getJson(self::API.'/read/inventory')->assertOk();
        foreach ([$visible, $visible->node, $visible->cluster, $visible->location] as $i => $record) {
            $response->assertJsonCount(1, "data.{$i}")->assertJsonPath("data.{$i}.0.uuid", $record->uuid);
        }
        foreach (['billing-secret', 'client-secret', 'password', 'token', 'notes', 'external_id', 'api_host', $other->uuid] as $secret) {
            $response->assertDontSee($secret);
        }
        $this->signIn(User::factory()->withTwoFactor()->withPermissions(['modules.use'])->create());
        $this->getJson(self::API.'/read/servers')->assertForbidden();
    }

    public function test_typed_routes_reject_invalid_input_before_running_the_handler(): void
    {
        $this->install($this->module(typed: true));
        $this->postJson(self::API.'/notes/typed', ['value' => 1])->assertUnprocessable();
        $this->postJson(self::API.'/notes/typed', ['value' => 'ok', 'extra' => true])->assertUnprocessable();
        $this->postJson(self::API.'/notes/typed', [])->assertUnprocessable();
        $this->assertDatabaseCount('module_values', 0);
        $this->postJson(self::API.'/notes/typed', ['value' => 'ok'])->assertJsonPath('status', 201);
        $this->getJson(self::API.'/read/typed')->assertJsonPath('data', 'ok');
        $this->signIn(User::factory()->withTwoFactor()->withPermissions(['modules.use', 'modules.act'])->create());
        $this->postJson(self::API.'/notes/typed', ['value' => 'denied'])->assertForbidden();
    }

    public function test_only_manage_routes_write_and_the_log_has_no_inputs(): void
    {
        $this->install($this->module());
        $this->getJson(self::API.'/read/write')->assertForbidden();
        $this->getJson(self::API.'/manage/write', ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();
        $this->assertDatabaseCount('module_values', 0);
        $this->postJson(self::API.'/notes/secretKey', ['value' => ['note' => 'secretBody']])
            ->assertExactJson(['status' => 201, 'data' => ['secretKey']]);
        $this->getJson(self::API.'/read/secretKey')->assertJsonPath('data.note', 'secretBody');
        $entry = AuditLog::query()->where('action', 'module.route_called')->where('result', 'succeeded')->sole();
        $this->assertEquals(['module' => 'sample-sensors', 'route' => 'save', 'result' => 201], $entry->properties);
        $this->assertStringNotContainsString('secretKey', json_encode($entry, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('secretBody', json_encode($entry, JSON_THROW_ON_ERROR));
        $this->deleteJson(self::API.'/notes/secretKey')->assertExactJson(['status' => 204, 'data' => null]);
        $this->assertDatabaseCount('module_values', 0);
    }

    public function test_store_quotas_include_replacements_and_history_is_deleted_separately(): void
    {
        $extension = $this->install($this->module());
        $store = new ModuleStore($extension, (int) auth()->id());
        $this->getJson(self::API.'/manage/key')->assertUnprocessable();
        $this->postJson(self::API.'/notes/item', ['value' => str_repeat('x', 65535)])->assertUnprocessable();
        $full = str_repeat('x', 65534);
        foreach (range(1, 128) as $i) {
            $store->change("item{$i}", $full, false);
        }
        $store->change('item1', $full, false);
        $this->postJson(self::API.'/notes/extra', ['value' => 0])->assertUnprocessable();
        $store->change('item1', 1, false);
        foreach (range(129, 1000) as $i) {
            $store->change("item{$i}", 1, false);
        }
        $this->postJson(self::API.'/notes/extra', ['value' => 0])->assertUnprocessable();
        $store->change('item1', 2, false);
        $this->assertCount(1000, $store->keys());
        $extensions = app(Extensions::class);
        $extensions->uninstall($extension);
        $this->assertSame(2, $store->get('item1'));
        $this->install($this->module());
        $this->getJson(self::API.'/read/item1')->assertJsonPath('data', 2);
        $extensions->uninstall($extension->refresh());
        $extensions->deleteHistory($extension);
        $this->assertSame(0, ModuleValue::query()->count());
    }

    public function test_frame_and_cookie_free_assets_are_restricted_to_one_token(): void
    {
        $this->install($this->module());
        $frame = $this->get(self::FRAME)->assertOk()->assertSeeInOrder(['id="app"', 'nonce="', 'rel="stylesheet"', 'type="module"'], false);
        $this->assertSame(1, preg_match('~src="([^"]+/module-files/[^"]+/ui/app.js)"~', $frame->getContent(), $match));
        $url = $match[1];
        $source = substr($url, 0, -strlen('app.js'));
        $policy = $frame->headers->get('Content-Security-Policy');
        foreach (['sandbox allow-scripts allow-forms', "script-src 'nonce-", "style-src {$source}", "font-src {$source}", "img-src {$source} data:",
            "connect-src 'none'", "base-uri 'none'", "form-action 'none'", "frame-ancestors 'self'"] as $directive) {
            $this->assertStringContainsString($directive, $policy);
        }
        $this->assertStringNotContainsString('allow-same-origin', $policy);
        $this->assertStringNotContainsString('unsafe-', $policy);
        $this->get($url, ['Origin' => 'null'])->assertOk()->assertContent('export default 1')
            ->assertHeader('Access-Control-Allow-Origin', '*')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeaderMissing('Set-Cookie');
        $this->get($source.'app.css')->assertOk();
        foreach (['missing.js', '%2e%2e/src/Extension.php', 'other%5capp.js', 'app.php'] as $path) {
            $this->get($source.$path)->assertNotFound();
        }
        $this->get(str_replace('/ui/app.js', '/src/Extension.php', $url))->assertNotFound();
        PanelSettings::save(['panel_networks' => ['203.0.113.0/24']]);
        $this->get($url)->assertForbidden();
    }

    public function test_tokens_check_the_user_version_expiry_and_present_access(): void
    {
        $extension = $this->install($this->module());
        $owner = auth()->user();
        $asset = $this->asset($extension);
        $user = $this->signIn(User::factory()->withTwoFactor()->withPermissions(['modules.use'])->create());
        $this->get($asset)->assertNotFound();
        $personal = $this->asset($extension);
        $this->get($personal)->assertOk();
        $user->forceFill(['permissions_deny' => ['modules.use']])->save();
        $this->get($personal)->assertNotFound();
        $this->signIn($owner);
        $this->post(self::URL, $this->update($this->module(version: '1.0.1')))->assertSessionHasNoErrors();
        $this->get($asset)->assertNotFound();
        $new = $this->asset($extension->refresh());
        $this->app['auth']->forgetGuards();
        $this->get($new)->assertOk();
        $this->travel(8)->hours();
        $this->get($new)->assertNotFound();
    }

    public function test_unavailable_modules_disappear_from_every_address_and_the_menu(): void
    {
        $extension = $this->install($this->module());
        $asset = $this->asset($extension);
        $closed = function () use ($asset): void {
            foreach ([self::BASE, self::FRAME, self::API.'/read/user', $asset] as $url) {
                $this->getJson($url)->assertNotFound();
            }
        };
        $hidden = function () use ($closed): void {
            $closed();
            $this->get('/admin/help')->assertInertia(fn (Assert $page) => $page->where('modules', []));
        };
        $extensions = app(Extensions::class);
        $extensions->setEnabled($extension, false);
        $hidden();
        $extensions->setEnabled($extension, true);
        config(['proxmotion.version' => '9.0.0']);
        $hidden();
        config(['proxmotion.version' => '1.1.0']);
        $publisher = ExtensionPublisher::query()->sole();
        $extensions->trustPublisher($publisher, false);
        $hidden();
        $extensions->trustPublisher($publisher, true);
        $file = $this->packages->path($extension->key, '1.0.0').'/ui/app.js';
        chmod($file, 0600);
        File::put($file, 'changed');
        // The menu, on every page, does not read the files.
        $closed();
        $extensions->repair($extension);
        $this->get($asset)->assertOk();
        $extensions->uninstall($extension);
        $hidden();
    }

    public function test_an_update_without_devices_pauses_existing_devices(): void
    {
        $extension = $this->install($this->package());
        $device = $extension->devices()->make()->forceFill([
            'name' => 'Rack', 'host' => '192.0.2.10', 'port' => 443, 'settings' => ['chassis' => '1'],
            'is_enabled' => true, 'next_read_at' => now(),
        ]);
        $device->save();
        $this->post(self::URL, $this->update($this->module(version: '1.1.0')))->assertSessionHasNoErrors();
        $this->assertFalse($device->refresh()->is_enabled);
        $this->assertSame(0, app(DeviceReader::class)->collect());
        $this->get(self::URL.'/sample-sensors')->assertInertia(fn (Assert $page) => $page->where('form', null)->has('devices.data', 1));
    }

    public function test_permission_expansion_requires_approval_for_the_inspected_version(): void
    {
        $this->install($this->module([]));
        $file = $this->module(['servers.view'], '1.0.1');
        $seen = $this->post(self::URL.'/inspect', ['package' => $file])->getSession()->get('extension_inspection');
        $this->assertSame(['View servers, their tasks and statistics'], $seen['details']['permissions']);
        $this->assertSame(['View servers, their tasks and statistics'], $seen['changes']['permissions']);
        $this->assertTrue($seen['expands']);
        $this->post(self::URL, [...$this->update($file), 'expansion' => false])->assertSessionHasErrors('package');
        $this->post(self::URL, $this->update($file))->assertSessionHasNoErrors();
    }

    public function test_the_rate_limit_is_shared_by_a_users_routes_only(): void
    {
        $this->install($this->module());
        for ($i = 0; $i < 60; $i++) {
            $this->getJson(self::API.'/unknown')->assertNotFound();
        }
        $this->getJson(self::API.'/read/user')->assertTooManyRequests()->assertJsonStructure(['message']);
        $this->signIn(User::factory()->withTwoFactor()->create());
        $this->getJson(self::API.'/read/user')->assertOk();
    }

    public function test_invalid_requests_crashes_and_limits_are_contained(): void
    {
        $this->install($this->module());
        foreach (['/read/a.b', '/read/%2e%2e', '/read/a%5cb', '/read//b', '/read/'.str_repeat('x', 65)] as $path) {
            $this->getJson(self::API.$path)->assertNotFound();
        }
        $this->postJson(self::API.'/notes/secret', ['value' => str_repeat('x', 262144)])->assertUnprocessable();
        $this->post(self::API.'/notes/secret', ['value' => 'form'])->assertUnprocessable();
        foreach (['crash', 'include', 'big', 'calls', 'slow'] as $id) {
            $this->getJson(self::API.'/manage/'.$id)->assertStatus(502)->assertJsonStructure(['message'])->assertDontSee('hidden-crash-message');
        }
        $this->getJson(self::API.'/read/user')->assertOk();
        $this->assertSame(5, AuditLog::query()->where('action', 'module.route_called')->where('result', 'failed')->count());
    }
}

<?php

declare(strict_types=1);

use App\Actions\CreateAdministrator;
use App\Domain\Apps\AppLogs;
use App\Domain\Apps\RecipeEditor;
use App\Domain\Backups\BackupSchedules;
use App\Domain\Infrastructure\FirewallChecker;
use App\Domain\Networking\ProtectedAddresses;
use App\Domain\Servers\ConsoleLinks;
use App\Domain\Servers\ConsoleSessions;
use App\Domain\Servers\GuestScripts;
use App\Domain\Usage\UsageInterruptions;
use App\Domain\Usage\UsageRollups;
use App\Enums\ApiScope;
use App\Enums\AppRecipeVersionStatus;
use App\Enums\BackupKind;
use App\Enums\BackupSchedule;
use App\Enums\GuestType;
use App\Enums\NetworkModel;
use App\Enums\OsPlatform;
use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\ApiToken;
use App\Models\AppLog;
use App\Models\AppRecipe;
use App\Models\AppRecipeVersion;
use App\Models\Backup;
use App\Models\BillingSystem;
use App\Models\Cluster;
use App\Models\DnsProvider;
use App\Models\GuestScriptLog;
use App\Models\IdempotencyKey;
use App\Models\Location;
use App\Models\Node;
use App\Models\OperatingSystem;
use App\Models\Package;
use App\Models\Server;
use App\Models\Storage;
use App\Models\Task;
use App\Models\UsageRollup;
use App\Models\UsageSample;
use App\Models\User;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Pipelines\ChangeResourcesPipeline;
use App\Provisioning\Pipelines\CreateContainerPipeline;
use App\Provisioning\Pipelines\DeleteBackupPipeline;
use App\Provisioning\Pipelines\TerminateServerPipeline;
use App\Provisioning\ResourceChange;
use App\Provisioning\ResourceChanger;
use App\Provisioning\ServerSpec;
use App\Provisioning\TaskFailer;
use App\Proxmox\Data\VmResource;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

test('task failer refuses cancelling create backup in prune stage and clears task secret', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Active]);
    $task = new Task;
    $task->forceFill([
        'server_id' => $server->id,
        'type' => TaskType::CreateBackup,
        'status' => TaskStatus::Running,
        'stage' => 'prune',
        'steps' => [],
        'secret' => 'sensitive-secret-value',
    ])->save();

    $failer = app(TaskFailer::class);

    expect($failer->canCancel($task))->toBeFalse();
    expect($failer->cancel($task, 'Cancelled'))->toBeFalse();
    expect($task->fresh()->status)->toBe(TaskStatus::Running);

    $failer->fail($task, 'Boom');
    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    expect($task->fresh()->secret)->toBeNull();
});

test('delete backup pipeline falls back to shared storage node when original node was removed', function () {
    $cluster = Cluster::factory()->create();
    $survivingNode = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve2']);
    $storage = new Storage;
    $storage->forceFill([
        'node_id' => $survivingNode->id,
        'name' => 'shared-bak',
        'type' => 'nfs',
        'is_shared' => true,
        'content' => ['backup'],
    ])->save();
    $server = Server::factory()->create([
        'cluster_id' => $cluster->id,
        'node_id' => $survivingNode->id,
        'vmid' => 105,
    ]);
    $backup = new Backup;
    $backup->forceFill([
        'server_id' => $server->id,
        'cluster_id' => $cluster->id,
        'node_id' => null,
        'vmid' => 105,
        'storage' => 'shared-bak',
        'volume' => 'shared-bak:backup/vzdump-qemu-105-2026_12_04.vma.zst',
        'kind' => BackupKind::Manual,
        'hostname' => $server->hostname,
        'disk_mib' => $server->disk_mib,
        'size_bytes' => 1024,
    ])->save();

    Http::fake([
        '*/nodes/pve2/storage/shared-bak/content*' => Http::response(['data' => []], 200),
        '*/access/permissions*' => Http::response(['data' => [
            '/vms/105' => ['VM.Backup' => 1],
            '/storage/shared-bak' => ['Datastore.Audit' => 1],
        ]], 200),
    ]);

    $upid = app(DeleteBackupPipeline::class)->startRemoval($backup);
    expect($upid)->toBeNull();
});

test('terminate server pipeline refuses deleting foreign vm on unprovisioned server', function () {
    $cluster = Cluster::factory()->create();
    $node = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve1']);
    $server = Server::factory()->create([
        'cluster_id' => $cluster->id,
        'node_id' => $node->id,
        'vmid' => 120,
        'status' => ServerStatus::Error,
        'origin' => ServerOrigin::Provisioned,
        'provisioned_at' => null,
    ]);
    $task = new Task;
    $task->forceFill([
        'server_id' => $server->id,
        'type' => TaskType::Terminate,
        'status' => TaskStatus::Running,
        'steps' => [],
    ])->save();

    Http::fake([
        '*/nodes/pve1/qemu/120/config' => Http::response([
            'data' => [
                'name' => 'someone-elses-vm',
                'description' => 'Owned by another system',
            ],
        ], 200),
    ]);

    expect(fn () => app(TerminateServerPipeline::class)->run($task))
        ->toThrow(ForeignVm::class);
});

test('billing api external_id filter does not ignore string zero', function () {
    $system = BillingSystem::factory()->create();
    [, $secret] = ApiToken::issue($system, 'WHMCS', [ApiScope::ServersRead]);

    $zero = Server::factory()->create(['billing_system_id' => $system->id, 'external_id' => '0']);
    Server::factory()->create(['billing_system_id' => $system->id, 'external_id' => '42']);

    $this->withHeader('Authorization', 'Bearer '.$secret)
        ->getJson('/api/v1/servers?external_id=0')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $zero->uuid);
});

test('dns provider update requires api_key when switching from none to powerdns', function () {
    $admin = User::factory()->withTwoFactor()->create();
    $provider = DnsProvider::query()->create([
        'name' => 'None DNS',
        'driver' => 'none',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.dns-providers.update', $provider), [
            'name' => 'PowerDNS',
            'driver' => 'powerdns',
            'api_url' => 'https://pdns.example.com',
            'api_key' => '',
        ])
        ->assertSessionHasErrors('api_key');
});

test('protected addresses include node address and ip-valued api_host', function () {
    $location = Location::factory()->create();
    $cluster = Cluster::factory()->create(['location_id' => $location->id]);
    Node::factory()->create([
        'cluster_id' => $cluster->id,
        'address' => '203.0.113.50',
        'api_host' => '203.0.113.51',
    ]);

    $protected = app(ProtectedAddresses::class)->nodeAddresses($location->id);

    expect($protected)->toContain('203.0.113.50');
    expect($protected)->toContain('203.0.113.51');
});

test('create administrator normalizes email to lowercase', function () {
    $user = app(CreateAdministrator::class)->create([
        'name' => 'Ops Admin',
        'email' => '  OPS.Admin@Example.COM  ',
        'password' => 'StrongPass!12345',
    ], null);

    expect($user->email)->toBe('ops.admin@example.com');
});

test('backup schedules nextAt returns null when server has zero backup slots', function () {
    $server = Server::factory()->create([
        'status' => ServerStatus::Active,
        'backup_slots' => 0,
        'backup_schedule' => BackupSchedule::Daily,
    ]);

    expect(BackupSchedules::nextAt($server, Carbon::now()))->toBeNull();
});

test('idempotency middleware reclaims abandoned pending keys older than five minutes', function () {
    $system = BillingSystem::factory()->create();
    [$token, $secret] = ApiToken::issue($system, 'WHMCS', [ApiScope::ServersWrite]);
    $server = Server::factory()->create(['billing_system_id' => $system->id, 'status' => ServerStatus::Active]);

    $stale = new IdempotencyKey;
    $stale->forceFill([
        'api_token_id' => $token->id,
        'key' => 'stale-key-1',
        'request_hash' => hash('sha256', 'old'),
        'status_code' => null,
        'created_at' => now()->subMinutes(10),
    ])->save();

    // Reusing the abandoned key should NOT return 409; it proceeds (422 validation on empty body proves it was reclaimed).
    $this->withHeaders([
        'Authorization' => 'Bearer '.$secret,
        'Idempotency-Key' => 'stale-key-1',
    ])->postJson("/api/v1/servers/{$server->uuid}/power", [])
        ->assertStatus(422);
});

test('console sessions honors maxExpiresAt cap and console link is single use', function () {
    $cluster = Cluster::factory()->create();
    $node = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve1']);
    $system = BillingSystem::factory()->create();
    [$token] = ApiToken::issue($system, 'WHMCS', [ApiScope::ServersSecrets]);
    $server = Server::factory()->create([
        'billing_system_id' => $system->id,
        'cluster_id' => $cluster->id,
        'node_id' => $node->id,
        'vmid' => 130,
        'status' => ServerStatus::Active,
    ]);

    $issued = app(ConsoleLinks::class)->issue($server, $token, '127.0.0.1');
    $pathParts = explode('/', (string) parse_url($issued['url'], PHP_URL_PATH));
    $nonce = end($pathParts);

    expect(app(ConsoleLinks::class)->redeem($server, (string) $nonce))->not->toBeNull();
    expect(app(ConsoleLinks::class)->redeem($server, (string) $nonce))->toBeNull();

    Http::fake([
        '*/nodes/pve1/qemu/130/vncproxy' => Http::response([
            'data' => ['port' => 5900, 'ticket' => 'PVEVNC:abc', 'password' => 'secret'],
        ], 200),
        // Read first: the console opens only for the server's own VM.
        '*/nodes/pve1/qemu/130/config' => Http::response(['data' => ['name' => $server->hostname]], 200),
    ]);

    $cap = Carbon::now()->addMinutes(2);
    $ticket = app(ConsoleSessions::class)->open($server, $token, '127.0.0.1', false, $cap);
    expect($ticket->expiresAt->lessThanOrEqualTo($cap))->toBeTrue();
});

test('app logs limit keeps valid utf-8 head when no newline exists near HEAD_BYTES', function () {
    $appLogs = app(AppLogs::class);
    $limit = (new ReflectionClass($appLogs))->getMethod('limit');
    $log = new AppLog;
    $log->head_bytes = 0;
    $log->omitted_bytes = 0;

    // Put a 3-byte UTF-8 character straddling AppLog::HEAD_BYTES (131072) with no newlines.
    $headPrefix = str_repeat('a', AppLog::HEAD_BYTES - 1).'€';
    $content = $headPrefix.str_repeat('b', AppLog::MAX_BYTES);

    $trimmed = $limit->invoke($appLogs, $log, $content);

    expect(mb_check_encoding($trimmed, 'UTF-8'))->toBeTrue()
        ->and($log->head_bytes)->toBe(AppLog::HEAD_BYTES - 1);
});

test('guest scripts tail scrubs invalid utf-8 and stays within MAX_OUTPUT_BYTES', function () {
    $tail = (new ReflectionClass(GuestScripts::class))->getMethod('tail');
    $output = str_repeat('€', 30000)."\xFFa\xFEtail";

    $result = $tail->invoke(null, $output);

    expect(mb_check_encoding($result, 'UTF-8'))->toBeTrue()
        ->and(strlen($result))->toBeLessThanOrEqual(GuestScriptLog::MAX_OUTPUT_BYTES)
        ->and(str_ends_with($result, 'tail'))->toBeTrue();
});

test('admin apps index and systems safely handle an invalid draft recipe without 500', function () {
    $admin = User::factory()->withTwoFactor()->create();
    $os = OperatingSystem::query()->create(['name' => 'Debian', 'slug' => 'debian-test', 'platform' => OsPlatform::Linux, 'kernel_family' => 'linux']);
    $version = $os->versions()->create(['version' => '12']);

    $app = new AppRecipe;
    $app->forceFill(['slug' => 'broken-draft', 'source' => AppRecipe::SOURCE_CUSTOM, 'name' => 'Broken Draft', 'category' => 'web', 'is_active' => true])->save();

    $draft = new AppRecipeVersion;
    $draft->forceFill([
        'app_recipe_id' => $app->id,
        'format' => 2,
        'version' => '1.0.0',
        'checksum' => hash('sha256', 'draft'),
        'definition' => ['format' => 999],
        'files' => [],
        'status' => AppRecipeVersionStatus::Draft,
    ])->save();

    $this->actingAs($admin)
        ->get(route('admin.apps.index'))
        ->assertOk();

    $this->actingAs($admin)
        ->put(route('admin.apps.systems', $app), ['os_version_ids' => [$version->id]])
        ->assertSessionHasErrors('os_version_ids');
});

test('firewall checker inspects lxc containers and not only qemu vms', function () {
    $cluster = Cluster::factory()->create();
    $node = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve1']);
    $server = Server::factory()->for($node)->status(ServerStatus::Active)->create([
        'guest_type' => GuestType::Lxc,
        'vmid' => 140,
    ]);

    Http::fake([
        '*/nodes/pve1/lxc/140/firewall/options' => Http::response(['data' => ['enable' => 0, 'ipfilter' => 0, 'macfilter' => 1]], 200),
        '*/nodes/pve1/lxc/140/config' => Http::response(['data' => ['net0' => 'name=eth0,bridge=vmbr0']], 200),
        '*/nodes/pve1/lxc/140/firewall/rules' => Http::response(['data' => []], 200),
        '*/nodes/pve1/lxc/140/firewall/ipset' => Http::response(['data' => []], 200),
    ]);

    $guests = [
        VmResource::fromArray(['vmid' => 140, 'type' => 'lxc', 'node' => 'pve1', 'status' => 'running']),
    ];

    $check = app(FirewallChecker::class)->check($cluster, $guests);

    expect($check->checkedServerIds)->toContain($server->id)
        ->and($check->findings)->not->toBeEmpty();
});

test('lxc destroy sends purge and destroy-unreferenced-disks parameters', function () {
    $cluster = Cluster::factory()->create();
    Http::fake([
        '*/nodes/pve1/lxc/145*' => Http::response(['data' => 'UPID:pve1:0001:0002:0003:vzdestroy:145:root@pam:'], 200),
    ]);

    app(ProxmoxClientFactory::class)->forCluster($cluster)->lxc('pve1')->destroy(145);

    Http::assertSent(fn ($request) => $request->method() === 'DELETE'
        && str_contains($request->url(), 'purge=1')
        && str_contains($request->url(), 'destroy-unreferenced-disks=1'));
});

test('terminate server pipeline refuses releasing qemu ips when vmid is still taken on cluster', function () {
    $cluster = Cluster::factory()->create();
    $node = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve1']);
    $server = Server::factory()->for($node)->status(ServerStatus::Active)->create([
        'vmid' => 150,
        'origin' => ServerOrigin::Provisioned,
        'provisioned_at' => now(),
    ]);
    $task = new Task;
    $task->forceFill(['server_id' => $server->id, 'type' => TaskType::Terminate, 'status' => TaskStatus::Running, 'steps' => []])->save();

    Http::fake([
        '*/nodes/pve1/qemu/150/config' => Http::response(['errors' => ['config' => 'Configuration file does not exist']], 500),
        '*/cluster/nextid*' => Http::response(['data' => null, 'errors' => ['vmid' => 'VM already exists']], 400),
    ]);

    expect(fn () => app(TerminateServerPipeline::class)->run($task))
        ->toThrow(RuntimeException::class, 'VMID is still in use');
});

test('create container pipeline records mac_address and preserves provisioned_at on reinstall', function () {
    $cluster = Cluster::factory()->create();
    $node = Node::factory()->create(['cluster_id' => $cluster->id, 'name' => 'pve1']);
    $originalProvisionedAt = Carbon::parse('2026-01-10 12:00:00');
    $server = Server::factory()->for($node)->status(ServerStatus::Active)->create([
        'guest_type' => GuestType::Lxc,
        'vmid' => 160,
        'provisioned_at' => $originalProvisionedAt,
        'mac_address' => null,
        'lxc_archive' => 'local:vztmpl/debian-12.tar.zst',
    ]);
    $task = new Task;
    $task->forceFill(['server_id' => $server->id, 'type' => TaskType::Reinstall, 'status' => TaskStatus::Running, 'steps' => []])->save();

    Http::fake([
        '*/nodes/pve1/lxc/160/config' => Http::response(['data' => [
            'description' => $server->lxcOwnershipMarker(),
            'net0' => 'name=eth0,hwaddr=BC:24:11:AA:BB:CC,bridge=vmbr0,firewall=1',
        ]], 200),
        '*/nodes/pve1/lxc/160/status/current' => Http::response(['data' => ['status' => 'running']], 200),
    ]);

    app(CreateContainerPipeline::class)->runStage($task, 'finish');

    $server->refresh();
    expect($server->mac_address)->toBe('bc:24:11:aa:bb:cc')
        ->and($server->provisioned_at?->equalTo($originalProvisionedAt))->toBeTrue();
});

test('resource changer keeps server disk_mib unchanged until proxmox resize succeeds', function () {
    Queue::fake();

    $cluster = Cluster::factory()->create();
    $node = Node::factory()->create([
        'cluster_id' => $cluster->id,
        'name' => 'pve1',
        'cpu_cores' => 16,
        'memory_bytes' => 64 * 1024 ** 3,
    ]);
    $storage = $node->storages()->forceCreate([
        'name' => 'local-lvm',
        'type' => 'lvmthin',
        'content' => ['images'],
        'is_shared' => false,
        'is_available' => true,
        'use_for_servers' => true,
        'total_bytes' => 500 * 1024 ** 3,
        'used_bytes' => 0,
    ]);
    $package = Package::factory()->create(['disk_mib' => 20480, 'ipv4_count' => 0, 'ipv6_count' => 0]);
    $server = Server::factory()->for($node)->for($storage)->status(ServerStatus::Active)->create([
        'package_id' => $package->id,
        'cpu_cores' => 2,
        'memory_mib' => 2048,
        'disk_mib' => 20480,
        'snapshot_slots' => 0,
        'backup_slots' => 0,
        'network_model' => NetworkModel::Bridged,
    ]);
    $admin = User::factory()->create();

    $spec = new ServerSpec(cpuCores: 4, memoryMib: 4096, diskMib: 40960, ipv4Count: 0, ipv6Count: 0, portSpeedMbps: 1000);
    $task = app(ResourceChanger::class)->request($server, new ResourceChange($spec, $package), $admin, null);

    expect($server->refresh()->disk_mib)->toBe(20480)
        ->and($task->input['target_disk_mib'])->toBe(40960);

    // Simulating a Proxmox resize failure keeps disk_mib at 20480.
    Http::fake([
        '*/cluster/resources*' => Http::response(['data' => []], 200),
        '*/nodes/pve1/qemu/*/config' => Http::response(['data' => ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G']], 200),
        '*/nodes/pve1/qemu/*/resize' => Http::response(['errors' => ['disk' => 'Out of space']], 500),
    ]);

    expect(fn () => app(ChangeResourcesPipeline::class)->run($task))->toThrow(RuntimeException::class);
    expect($server->refresh()->disk_mib)->toBe(20480);
});

test('usage rollups keep dst fall-back hours separate without colliding', function () {
    config(['app.timezone' => 'Europe/Berlin']);

    $server = Server::factory()->create();

    // 00:30 UTC (02:30+02:00 CEST) and 01:30 UTC (02:30+01:00 CET) on Europe/Berlin DST fall-back day.
    UsageSample::query()->insert([
        ['server_id' => $server->id, 'sampled_at' => '2026-10-25 00:30:00', 'status' => 'running', 'cpu_percent' => 10.0, 'net_in_bytes' => 100, 'net_out_bytes' => 200],
        ['server_id' => $server->id, 'sampled_at' => '2026-10-25 01:30:00', 'status' => 'running', 'cpu_percent' => 30.0, 'net_in_bytes' => 300, 'net_out_bytes' => 400],
    ]);

    app(UsageRollups::class)->roll([$server->id], Carbon::parse('2026-10-25 01:45:00', 'UTC'));

    $hours = UsageRollup::query()->where('server_id', $server->id)->where('resolution', UsageRollup::HOUR)->orderBy('starts_at')->get();
    $day = UsageRollup::query()->where('server_id', $server->id)->where('resolution', UsageRollup::DAY)->sole();

    expect($hours)->toHaveCount(2)
        ->and($hours[0]->in_bytes)->toBe(100)
        ->and($hours[1]->in_bytes)->toBe(300)
        ->and($day->samples)->toBe(2)
        ->and($day->in_bytes)->toBe(400)
        ->and($day->cpu_percent)->toBe(20.0);
});

test('recovered hours land in the local day that contains them', function () {
    config(['app.timezone' => 'Europe/Istanbul']);
    $server = Server::factory()->create();

    // 21:00 UTC is 00:00 in Istanbul: the hour belongs to the local day starting then.
    $hour = Carbon::parse('2026-10-14 21:00:00', 'UTC')->getTimestamp();
    app(UsageRollups::class)->recoverHours($server->id, [
        $hour => ['cpu_percent' => 20.0],
        $hour + 1800 => ['cpu_percent' => 40.0],
    ]);

    $days = UsageRollup::query()->where('server_id', $server->id)->where('resolution', UsageRollup::DAY)->get();

    expect($days)->toHaveCount(1)
        ->and($days[0]->starts_at->utc()->toDateTimeString())->toBe('2026-10-14 21:00:00')
        ->and($days[0]->cpu_percent)->toBe(30.0);
});

test('completing an interruption keeps its local wall-clock slots', function () {
    $zone = date_default_timezone_get();
    config(['app.timezone' => 'Europe/Istanbul']);
    date_default_timezone_set('Europe/Istanbul');

    try {
        $server = Server::factory()->create();
        // checkpoint() and record() store now() as the panel's wall time.
        $id = DB::table('usage_interruptions')->insertGetId(['server_id' => $server->id, 'cluster_id' => $server->cluster_id,
            'node_id' => $server->node_id, 'vmid' => $server->vmid, 'memory_mib' => $server->memory_mib,
            'slot' => '2026-10-15 00:00:00', 'ends_at' => '2026-10-15 00:15:00', 'reason' => 'api']);
        $start = Carbon::parse('2026-10-15 00:00:00', 'Europe/Istanbul')->getTimestamp();

        UsageInterruptions::complete([$id], [$start => true, $start + 300 => true, $start + 600 => true]);

        $row = DB::table('usage_interruptions')->where('server_id', $server->id)->sole();
        expect((string) $row->slot)->toBe('2026-10-15 00:00:00')
            ->and((string) $row->ends_at)->toBe('2026-10-15 00:15:00')
            ->and((bool) $row->recovered)->toBeTrue();
    } finally {
        date_default_timezone_set($zone);
    }
});

test('recipe editor localVersion handles null upstream and diff accepts long version names', function () {
    $admin = User::factory()->withTwoFactor()->create();
    $app = new AppRecipe;
    $app->forceFill(['slug' => 'local-app', 'source' => AppRecipe::SOURCE_CUSTOM, 'name' => 'Local App', 'category' => 'web', 'is_active' => true])->save();

    $v1 = new AppRecipeVersion;
    $v1->forceFill([
        'app_recipe_id' => $app->id,
        'format' => 2,
        'version' => '1.0.0-local.10000000000',
        'checksum' => hash('sha256', 'v1'),
        'definition' => ['format' => 2, 'slug' => 'local-app', 'name' => 'Local App', 'category' => 'web', 'description' => ['en' => 'Test']],
        'files' => ['install.sh' => 'echo ok'],
        'status' => AppRecipeVersionStatus::Published,
    ])->save();

    $v2 = new AppRecipeVersion;
    $v2->forceFill([
        'app_recipe_id' => $app->id,
        'format' => 2,
        'version' => '1.0.0-local.10000000001',
        'checksum' => hash('sha256', 'v2'),
        'definition' => ['format' => 2, 'slug' => 'local-app', 'name' => 'Local App', 'category' => 'web', 'description' => ['en' => 'Test']],
        'files' => ['install.sh' => 'echo ok2'],
        'status' => AppRecipeVersionStatus::Published,
    ])->save();

    $localVersion = (new ReflectionClass(RecipeEditor::class))->getMethod('localVersion');
    expect($localVersion->invoke(app(RecipeEditor::class), $app))->toBe('1.0.0-local.10000000002');

    $this->actingAs($admin)
        ->getJson(route('admin.apps.diff', $app).'?from=1.0.0-local.10000000000&to=1.0.0-local.10000000001')
        ->assertOk()
        ->assertJsonStructure(['diff']);
});

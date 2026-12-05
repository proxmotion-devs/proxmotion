<?php

declare(strict_types=1);

use App\Actions\CreateAdministrator;
use App\Domain\Backups\BackupSchedules;
use App\Domain\Networking\ProtectedAddresses;
use App\Domain\Servers\ConsoleLinks;
use App\Domain\Servers\ConsoleSessions;
use App\Enums\ApiScope;
use App\Enums\BackupKind;
use App\Enums\BackupSchedule;
use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\ApiToken;
use App\Models\Backup;
use App\Models\BillingSystem;
use App\Models\Cluster;
use App\Models\DnsProvider;
use App\Models\IdempotencyKey;
use App\Models\Location;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Pipelines\DeleteBackupPipeline;
use App\Provisioning\Pipelines\TerminateServerPipeline;
use App\Provisioning\TaskFailer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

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
    ]);

    $cap = Carbon::now()->addMinutes(2);
    $ticket = app(ConsoleSessions::class)->open($server, $token, '127.0.0.1', false, $cap);
    expect($ticket->expiresAt->lessThanOrEqualTo($cap))->toBeTrue();
});

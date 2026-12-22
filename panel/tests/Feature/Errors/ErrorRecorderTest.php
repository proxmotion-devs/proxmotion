<?php

declare(strict_types=1);

namespace Tests\Feature\Errors;

use App\Domain\Errors\ErrorCode;
use App\Domain\Errors\ErrorEvent;
use App\Domain\Errors\ErrorRecorder;
use App\Domain\Errors\ErrorSpool;
use App\Domain\Errors\ExceptionCodes;
use App\Domain\Networking\ReverseDns\ReverseDnsFailed;
use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\Servers\ServerVerifier;
use App\Enums\TaskStatus;
use App\Models\AuditLog;
use App\Models\ErrorGroup;
use App\Models\ErrorOccurrence;
use App\Models\Server;
use App\Provisioning\ServerCreator;
use App\Proxmox\Exceptions\ProxmoxAuthenticationFailed;
use App\Proxmox\Exceptions\ProxmoxTlsVerificationFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * What the error center records (docs/adr/0073 §1, 2, 4).
 */
class ErrorRecorderTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory(ErrorSpool::directory());
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory(ErrorSpool::directory()));
    }

    private function recorder(): ErrorRecorder
    {
        return app(ErrorRecorder::class);
    }

    private function capture(string $message = 'It broke', bool $condition = false, ?string $key = null): void
    {
        $this->recorder()->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::Unknown, 'panel', message: $message, parameters: ['exception' => 'X'], key: $key, condition: $condition));
    }

    public function test_repeats_are_counted_with_one_sample_per_minute(): void
    {
        $this->freezeTime();
        $this->capture('Disk 1 broke');
        $this->capture('Disk 2 broke');
        $this->travel(2)->minutes();
        $this->capture('Disk 3 broke');
        $this->capture('Something else');

        $group = ErrorGroup::query()->where('summary', 'like', 'Disk%')->sole();
        $this->assertSame([3, 3, 2], [$group->occurrences, $group->generation, $group->samples()->count()]);
        $this->assertSame(2, ErrorGroup::query()->count());
    }

    public function test_one_failure_seen_twice_is_counted_once(): void
    {
        $this->capture(key: 'task:1');
        $this->capture(key: 'task:1');

        $this->assertSame(1, ErrorGroup::query()->sole()->occurrences);
    }

    public function test_a_lasting_state_is_counted_when_it_begins(): void
    {
        $this->capture(condition: true);
        $this->capture(condition: true);
        $this->assertSame(1, ErrorGroup::query()->sole()->occurrences);

        $this->recorder()->recover('panel');
        $this->assertNotNull(ErrorGroup::query()->sole()->recovered_at);

        $this->capture(condition: true);
        $group = ErrorGroup::query()->sole();
        $this->assertSame([2, null], [$group->occurrences, $group->recovered_at]);
    }

    public function test_without_the_database_errors_wait_on_the_disk_and_are_recorded_once(): void
    {
        Schema::rename('error_groups', 'error_groups_gone');
        $this->capture('password=hunter2 while the database was down');
        Schema::rename('error_groups_gone', 'error_groups');

        $spool = (string) file_get_contents(ErrorSpool::directory().'/events.jsonl');
        $this->assertStringNotContainsString('hunter2', $spool);
        $this->assertSame(0, ErrorGroup::query()->count());

        $this->artisan('errors:collect')->assertSuccessful();
        $this->assertSame(1, ErrorGroup::query()->where('code', 'unknown_error')->sole()->occurrences);

        // The same line again, e.g. after a crash between recording and deleting it.
        file_put_contents(ErrorSpool::directory().'/events.jsonl', $spool."damaged\n");
        $this->artisan('errors:collect')->assertSuccessful();
        $this->assertSame(1, ErrorGroup::query()->where('code', 'unknown_error')->sole()->occurrences);
    }

    public function test_a_flood_of_new_errors_is_capped_and_says_so(): void
    {
        for ($i = 0; $i < 203; $i++) {
            $this->recorder()->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::Unknown, 'panel', "operation-{$i}"));
        }

        $this->assertSame(200, ErrorGroup::query()->where('code', 'unknown_error')->count());
        $dropped = ErrorGroup::query()->where('code', 'errors_dropped')->sole();
        $this->assertSame([3, ['count' => '3']], [$dropped->occurrences, $dropped->parameters]);
    }

    public function test_capturing_never_throws(): void
    {
        $this->recorder()->capture(fn () => throw new RuntimeException('in the adapter'));

        $this->assertSame(0, ErrorGroup::query()->count());
    }

    public function test_exceptions_get_their_codes(): void
    {
        $codes = array_map(fn (\Throwable $e): ?string => ExceptionCodes::for($e)?->value, [
            new ProxmoxTlsVerificationFailed('x'), new ProxmoxUnreachable('x'), new ProxmoxAuthenticationFailed('x'),
            new TransportException('x'), new \RedisException('x'), new \PDOException('x'), new RuntimeException('x'),
        ]);

        $this->assertSame(['proxmox_tls_failed', 'proxmox_unreachable', 'proxmox_access_denied', 'mail_delivery_failed', 'redis_unavailable', 'database_failed', null], $codes);
        $this->assertSame(ErrorCode::NetworkBridgeMissing, ExceptionCodes::forMessage("bridge 'vmbr9' does not exist"));
        $this->assertSame(ErrorCode::StorageFull, ExceptionCodes::forMessage('write failed: No space left on device'));
        $this->assertSame(ErrorCode::VmLocked, ExceptionCodes::forMessage('VM is locked (backup)'));
        $this->assertTrue(is_a(ReverseDnsFailed::class, \Throwable::class, true) && is_a(PanelBackupFailed::class, \Throwable::class, true));
        $this->assertStringNotContainsString('secret', ExceptionCodes::message(new \PDOException('insert secret')));
    }

    public function test_a_failed_request_is_recorded_with_the_reference_its_error_page_shows(): void
    {
        config(['app.debug' => false]);
        Route::get('error-probe', fn () => throw new RuntimeException('token=abcdef broke'))->name('error-probe')->middleware('web');

        $response = $this->get('error-probe?password=hunter2');

        $response->assertStatus(500);
        $group = ErrorGroup::query()->sole();
        $sample = ErrorOccurrence::query()->sole();
        $this->assertSame(['web_request_failed', 'error-probe'], [$group->code, $group->operation]);
        $response->assertInertia(fn ($page) => $page->component('errors/Show')->where('reference', $sample->correlation_id));
        $this->assertStringNotContainsString('hunter2', (string) json_encode([$group, $sample]));
        $this->assertStringNotContainsString('abcdef', (string) json_encode([$group, $sample]));
    }

    public function test_a_missing_page_and_a_refused_form_are_no_errors(): void
    {
        $this->get('no-such-page')->assertNotFound();
        $this->post('login', [])->assertSessionHasErrors();

        $this->assertSame(0, ErrorGroup::query()->count());
    }

    public function test_an_unreachable_gateway_names_bridge_and_vlan_and_recovers(): void
    {
        $this->buildInfrastructure();
        $this->ipv4Pool->forceFill(['vlan_tag' => 429])->save();
        $proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $proxmox->verifyOutput[100] = "hostname=web1.example.com\ndisk=42949672960\ngateway=203.0.113.1 fail\ndns=ok\n";

        $server = app(ServerCreator::class)->create($this->order())->refresh();

        $group = ErrorGroup::query()->where('code', 'guest_gateway_unreachable')->sole();
        $this->assertSame(['gateway' => '203.0.113.1', 'bridge' => 'vmbr0', 'vlan' => '429'], array_slice($group->parameters ?? [], 0, 3));
        $this->assertSame([$server->uuid, $this->node->id, 'servers.view'], [$group->subject_uuid, $group->node_id, $group->permission]);

        unset($proxmox->verifyOutput[100]);
        app(ServerVerifier::class)->verify($server);
        $this->assertNotNull($group->refresh()->recovered_at);
    }

    public function test_a_failed_server_operation_is_one_error_about_the_server(): void
    {
        $this->buildInfrastructure();
        // No template on Proxmox: the clone fails.
        (new FakeProxmoxCluster)->install();

        $server = app(ServerCreator::class)->create($this->order())->refresh();

        $this->assertSame(TaskStatus::Failed, $server->tasks()->sole()->status);
        $group = ErrorGroup::query()->sole();
        $this->assertSame(['task', Server::class, $server->uuid, 1], [$group->source, 'App\\Models\\'.$group->subject_type, $group->subject_uuid, $group->occurrences]);
    }

    public function test_old_samples_and_errors_are_deleted_and_counted_in_the_activity_log(): void
    {
        $this->capture('Old');
        $this->travel(31)->days();
        $this->capture('Newer');
        $this->artisan('errors:prune')->assertSuccessful();
        $this->assertSame([2, 1], [ErrorGroup::query()->count(), ErrorOccurrence::query()->count()]);

        $this->travel(60)->days();
        $this->artisan('errors:prune')->assertSuccessful();
        $this->assertSame('Newer', ErrorGroup::query()->sole()->summary);
        $this->assertSame(2, AuditLog::query()->where('action', 'errors.pruned')->count());
    }
}

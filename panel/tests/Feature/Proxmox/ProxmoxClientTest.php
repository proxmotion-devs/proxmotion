<?php

namespace Tests\Feature\Proxmox;

use App\Proxmox\Data\RemoteEndpoint;
use App\Proxmox\Data\Upid;
use App\Proxmox\Exceptions\ProxmoxAuthenticationFailed;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\Exceptions\ProxmoxTaskFailed;
use App\Proxmox\Exceptions\ProxmoxTlsVerificationFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\ProxmoxConnection;
use App\Proxmox\TaskWaiter;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use ReflectionMethod;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

class ProxmoxClientTest extends TestCase
{
    use FakesProxmox;

    private const UPID = 'UPID:pve1:0001A2B3:0C4D5E6F:6512ABCD:qmclone:100:proxmotion@pve!panel:';

    private function client(array $hosts = ['pve1.example.com']): ProxmoxClient
    {
        return app(ProxmoxClientFactory::class)->make(new ProxmoxConnection(
            hosts: $hosts,
            port: 8006,
            tokenId: 'proxmotion@pve!panel',
            tokenSecret: 'secret-token-value',
        ));
    }

    public function test_it_sends_the_api_token_and_unwraps_data()
    {
        $this->fakeProxmox();

        $this->assertSame('8.4.1', $this->client()->version());

        Http::assertSent(fn (Request $request) => $request->url() === 'https://pve1.example.com:8006/api2/json/version'
            && $request->hasHeader('Authorization', 'PVEAPIToken=proxmotion@pve!panel=secret-token-value'));
    }

    public function test_it_wraps_ipv6_hosts_in_brackets()
    {
        $this->fakeProxmox();

        $this->client(['2001:db8::10'])->version();

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://[2001:db8::10]:8006/api2/json/'));
    }

    public function test_lxc_create_keeps_the_container_stopped_and_unprivileged(): void
    {
        $upid = 'UPID:pve1:0001A2B3:0C4D5E6F:6512ABCD:vzcreate:100:proxmotion@pve!panel:';
        Http::preventStrayRequests()->fake([
            'https://pve1.example.com:8006/api2/json/nodes/pve1/lxc' => Http::response(['data' => $upid]),
        ]);

        $task = $this->client()->lxc('pve1')->create([
            'vmid' => 100,
            'ostemplate' => 'local:vztmpl/debian.tar.zst',
            'rootfs' => 'local-lvm:8',
            'hostname' => 'container.example.com',
            'cores' => 1,
            'memory' => 512,
            'net0' => 'name=eth0,bridge=vmbr0,firewall=1,ip=192.0.2.10/24,gw=192.0.2.1',
        ]);

        $this->assertSame($upid, $task->value);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && (string) $request['unprivileged'] === '1'
            && (string) $request['start'] === '0'
            && (string) $request['onboot'] === '0');
    }

    public function test_it_fails_over_to_the_next_host()
    {
        Http::preventStrayRequests()->fake([
            'https://pve1.example.com:8006/*' => fn () => throw new ConnectionException('Connection refused'),
            'https://pve2.example.com:8006/*' => $this->proxmoxFixture('version'),
        ]);

        $this->assertSame('8.4.1', $this->client(['pve1.example.com', 'pve2.example.com'])->version());
    }

    public function test_a_dead_host_is_tried_last_for_a_while()
    {
        Sleep::fake();
        $sent = [];
        $down = true;
        Http::preventStrayRequests()->fake(['*' => function (Request $request) use (&$sent, &$down) {
            $sent[] = $host = (string) parse_url($request->url(), PHP_URL_HOST);

            if ($host === 'pve1.example.com' && $down) {
                throw new ConnectionException('cURL error 28: Failed to connect to pve1.example.com port 8006 after 5002 ms: Timeout was reached');
            }

            return $this->proxmoxFixture('version');
        }]);
        $hosts = ['pve1.example.com', 'pve2.example.com'];

        $this->client($hosts)->version();
        $this->assertSame(['pve1.example.com', 'pve1.example.com', 'pve2.example.com'], $sent);

        // Another request, also of another worker, does not wait for it again.
        $sent = [];
        $this->client($hosts)->version();
        $this->assertSame(['pve2.example.com'], $sent);

        // Back in its place later.
        $sent = [];
        $down = false;
        $this->travel(3)->minutes();
        $this->client($hosts)->version();
        $this->assertSame(['pve1.example.com'], $sent);
    }

    public function test_a_host_that_answers_too_late_is_tried_last_for_a_while()
    {
        $sent = [];
        Http::preventStrayRequests()->fake(['*' => function (Request $request) use (&$sent) {
            $sent[] = $host = (string) parse_url($request->url(), PHP_URL_HOST);

            if ($host === 'pve1.example.com') {
                throw new ConnectionException('cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received');
            }

            return $this->proxmoxFixture('version');
        }]);
        $hosts = ['pve1.example.com', 'pve2.example.com'];

        $this->client($hosts)->version();
        $this->client($hosts)->version();
        $this->assertSame(['pve1.example.com', 'pve2.example.com', 'pve2.example.com'], $sent);

        try {
            $this->client(['pve1.example.com'])->version();
            $this->fail('No host answered.');
        } catch (ProxmoxUnreachable $e) {
            $this->assertTrue($e->timedOut);
            $this->assertFalse($e->maybeSent);
        }
    }

    public function test_a_node_that_answers_too_late_does_not_hold_up_every_request_about_it()
    {
        $sent = [];
        $slow = true;
        Http::preventStrayRequests()->fake(['*' => function (Request $request, array $options) use (&$sent, &$slow) {
            $sent[] = parse_url($request->url(), PHP_URL_HOST).' '.$options['timeout'];

            if ($slow && str_contains($request->url(), '/nodes/pve1/')) {
                throw new ConnectionException('cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received');
            }

            return $this->proxmoxFixture('version');
        }]);
        $client = $this->client(['pve1.example.com', 'pve2.example.com']);
        $read = function (string $path) use ($client, &$sent): array {
            $sent = [];
            try {
                $client->get($path);
            } catch (ProxmoxUnreachable) {
            }

            return $sent;
        };

        $this->assertCount(2, $read('/nodes/pve1/disks/list'));
        // Known to be slow: one host, a short wait. Other nodes and the cluster are not affected.
        $this->assertSame(['pve1.example.com 5'], $read('/nodes/pve1/disks/zfs'));
        $this->assertSame(['pve1.example.com 20'], $read('/nodes/pve2/disks/list'));
        $this->assertSame(['pve1.example.com 20'], $read('/cluster/status'));

        $slow = false;
        $this->assertSame(['pve1.example.com 5'], $read('/nodes/pve1/disks/list'));
        $this->assertSame(['pve1.example.com 20'], $read('/nodes/pve1/disks/list'));
    }

    public function test_a_connection_that_could_not_be_established_is_tried_again_once()
    {
        Sleep::fake();
        $attempts = 0;
        Http::preventStrayRequests()->fake([
            '*' => function () use (&$attempts) {
                if (++$attempts === 1) {
                    throw new ConnectionException('cURL error 28: Connection timed out after 5003 milliseconds (see https://curl.se/libcurl/c/libcurl-errors.html)');
                }

                return $this->proxmoxFixture('version');
            },
        ]);

        $this->assertSame('8.4.1', $this->client()->post('/version')['version'] ?? null);
        $this->assertSame(2, $attempts, 'Not connected means not sent: even a POST may be sent again.');
        Sleep::assertSleptTimes(1);
    }

    public function test_a_connect_timeout_worded_by_curl_8_is_tried_again_once()
    {
        Sleep::fake();
        $attempts = 0;
        Http::preventStrayRequests()->fake([
            '*' => function () use (&$attempts) {
                if (++$attempts === 1) {
                    throw new ConnectionException('cURL error 28: Failed to connect to 192.0.2.10 port 8006 after 5002 ms: Timeout was reached (see https://curl.se/libcurl/c/libcurl-errors.html)');
                }

                return $this->proxmoxFixture('version');
            },
        ]);

        $this->assertSame('8.4.1', $this->client()->post('/version')['version'] ?? null);
        $this->assertSame(2, $attempts);
    }

    public function test_a_timeout_after_the_request_was_sent_is_not_repeated()
    {
        $attempts = 0;
        Http::preventStrayRequests()->fake([
            '*' => function () use (&$attempts) {
                $attempts++;

                throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received');
            },
        ]);

        try {
            $this->client()->post('/nodes/pve1/qemu/100/status/start');
            $this->fail('No exception.');
        } catch (ProxmoxUnreachable) {
        }

        $this->assertSame(1, $attempts, 'The request may have reached Proxmox: never send it twice.');
    }

    public function test_a_remote_migration_names_its_target_when_it_is_refused_or_not_answered(): void
    {
        $endpoint = new RemoteEndpoint('pve9.example.com', 8006, 'in@pve!move', 'incoming-secret');
        $answers = [
            Http::response(['data' => null], 500, ['Content-Type' => 'application/json']),
            // pveproxy gives up after 30 s; Proxmox waits up to 60 s for the target (PVE 9.3.1).
            Http::response('', 596, ['Content-Type' => 'application/json']),
        ];
        Http::fake(function () use (&$answers) {
            return array_shift($answers);
        });

        try {
            $this->client()->qemu('pve1')->remoteMigrate(100, $endpoint, 100, 'local-lvm', 'vmbr0', online: true);
            $this->fail('The refused migration was not reported.');
        } catch (ProxmoxRequestFailed $e) {
            $this->assertStringStartsWith('Proxmox on pve1 could not start the migration to pve9.example.com:8006: ', $e->getMessage());
            $this->assertStringNotContainsString('incoming-secret', $e->getMessage());
        }

        try {
            $this->client()->qemu('pve1')->remoteMigrate(100, $endpoint, 100, 'local-lvm', 'vmbr0', online: true);
            $this->fail('The lost answer was not reported.');
        } catch (ProxmoxUnreachable $e) {
            $this->assertTrue($e->maybeSent);
            $this->assertStringStartsWith('Proxmox on pve1 did not answer while it contacted the target pve9.example.com:8006', $e->getMessage());
        }
    }

    public function test_a_write_pveproxy_could_not_forward_may_have_been_received(): void
    {
        $sent = [];

        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = $request->method().' '.parse_url($request->url(), PHP_URL_HOST);

            return Http::response('', 596, ['Content-Type' => 'application/json']);
        });

        try {
            $this->client(['pve1.example.com', 'pve2.example.com'])->post('/nodes/pve2/qemu/100/status/start');
            $this->fail('The lost answer was not reported.');
        } catch (ProxmoxUnreachable $e) {
            $this->assertTrue($e->maybeSent);
        }

        $this->assertSame(['POST pve1.example.com'], $sent, 'Never sent again, nor to another host.');

        $this->expectException(ProxmoxRequestFailed::class);
        $this->client()->get('/nodes/pve2/qemu/100/status/current');
    }

    public function test_it_reports_when_no_host_is_reachable()
    {
        Http::preventStrayRequests()->fake([
            '*' => fn () => throw new ConnectionException('Connection refused'),
        ]);

        $this->expectException(ProxmoxUnreachable::class);
        $this->expectExceptionMessage('pve1.example.com, pve2.example.com');

        $this->client(['pve1.example.com', 'pve2.example.com'])->version();
    }

    public function test_certificate_errors_are_reported_as_tls_failures()
    {
        Http::preventStrayRequests()->fake([
            '*' => fn () => throw new ConnectionException('cURL error 60: SSL certificate OpenSSL verify result: unable to get local issuer certificate (20)'),
        ]);

        $this->expectException(ProxmoxTlsVerificationFailed::class);
        $this->expectExceptionMessage('pve1.example.com');

        $this->client()->version();
    }

    public function test_an_invalid_token_raises_an_authentication_error_without_leaking_the_secret()
    {
        Http::preventStrayRequests()->fake(['*' => Http::response(['data' => null], 401)]);

        try {
            $this->client()->version();
            $this->fail('Expected an exception.');
        } catch (ProxmoxAuthenticationFailed $e) {
            $this->assertStringNotContainsString('secret-token-value', $e->getMessage());
        }
    }

    public function test_request_errors_include_the_proxmox_reason_and_details()
    {
        Http::preventStrayRequests()->fake([
            '*' => Http::response(['data' => null, 'errors' => ['vmid' => 'invalid format']], 400, []),
        ]);

        try {
            $this->client()->post('/nodes/pve1/qemu', ['vmid' => 'abc']);
            $this->fail('Expected an exception.');
        } catch (ProxmoxRequestFailed $e) {
            $this->assertSame(400, $e->status);
            $this->assertStringContainsString('vmid: invalid format', $e->getMessage());
        }
    }

    public function test_sensitive_request_errors_keep_only_safe_details(): void
    {
        $password = 'test-password/with-symbols';
        $key = 'ssh-ed25519 a-public-key test@example.com';
        Http::preventStrayRequests()->fake(fn () => Create::promiseFor(new Response(400, ['Content-Type' => 'application/json'], json_encode([
            'errors' => ['cipassword' => $password, 'sshkeys' => $key, 'vmid' => 'invalid format'],
        ], JSON_THROW_ON_ERROR), '1.1', 'Rejected '.rawurlencode($password).' using secret-token-value')));

        try {
            $this->client()->put('/nodes/pve1/qemu/100/config', ['cipassword' => $password, 'sshkeys' => $key]);
            $this->fail('Expected an exception.');
        } catch (ProxmoxRequestFailed $error) {
            foreach ([$password, rawurlencode($password), $key, 'secret-token-value'] as $sensitive) {
                $this->assertStringNotContainsString($sensitive, $error->getMessage());
            }

            $this->assertStringContainsString('cipassword: Invalid value.', $error->getMessage());
            $this->assertStringContainsString('sshkeys: Invalid value.', $error->getMessage());
            $this->assertStringContainsString('vmid: invalid format', $error->getMessage());
        }
    }

    public function test_a_remote_migration_error_never_echoes_the_target_token(): void
    {
        $endpoint = new RemoteEndpoint('192.0.2.20', 8006, 'move@pve!incoming', 'target/secret+value', 'AA:BB');
        $value = $endpoint->toParameter();
        Http::preventStrayRequests()->fake(fn () => Create::promiseFor(new Response(400, ['Content-Type' => 'application/json'], json_encode([
            'errors' => ['target-endpoint' => $value, 'target-storage' => 'cannot use target/secret+value'],
        ], JSON_THROW_ON_ERROR), '1.1', 'Rejected '.rawurlencode('target/secret+value'))));

        try {
            $this->client()->post('/nodes/pve1/qemu/100/remote_migrate', ['target-endpoint' => $value, 'target-storage' => 'local-lvm']);
            $this->fail('Expected an exception.');
        } catch (ProxmoxRequestFailed $error) {
            $this->assertStringContainsString('target-endpoint: Invalid value.', $error->getMessage());
            foreach (['target/secret+value', rawurlencode('target/secret+value'), urlencode('target/secret+value')] as $sensitive) {
                $this->assertStringNotContainsString($sensitive, $error->getMessage());
            }
        }

        foreach (['target/secret+value', 'target%2Fsecret%2Bvalue', 'target%2Fsecret%2Bvalue', 'target\/secret+value'] as $text) {
            $this->assertStringNotContainsString('secret', $endpoint->mask("failed: {$text}"));
        }
    }

    public function test_guest_agent_errors_do_not_echo_private_input_or_file_data(): void
    {
        $secret = 'a-test-guest-secret';
        $encoded = base64_encode($secret);
        Http::preventStrayRequests()->fake([
            '*/agent/exec' => Http::response(['errors' => ['input-data' => $secret, 'command' => "Could not use {$secret}"]], 400),
            '*/agent/file-write' => Http::response(['errors' => ['content' => $encoded]], 400),
        ]);

        $agent = $this->client()->guestAgent('pve1');
        foreach ([
            'input-data' => fn () => $agent->exec(100, ['test-script'], $secret."\n"),
            'content' => fn () => $agent->writeFile(100, '/tmp/test-file', $secret),
        ] as $field => $call) {
            try {
                $call();
                $this->fail('Expected an exception.');
            } catch (ProxmoxRequestFailed $error) {
                $this->assertStringContainsString($field.': Invalid value.', $error->getMessage());
                $this->assertStringNotContainsString($secret, $error->getMessage());
                $this->assertStringNotContainsString($encoded, $error->getMessage());
            }
        }
    }

    public function test_ipset_changes_encode_the_name_as_one_path_segment(): void
    {
        $path = '/nodes/pve1/qemu/100/firewall/ipset/test%2Fset';
        Http::preventStrayRequests()->fake([
            '*'.$path => Http::response(['data' => [['cidr' => '192.0.2.0/24']]]),
            '*' => Http::response(['data' => null]),
        ]);

        // Production only generates fixed names. Exercise the shared path builder with a reserved character.
        $guest = $this->client()->qemu('pve1');
        (new ReflectionMethod($guest, 'syncIpset'))->invoke($guest, 100, 'test/set', ['198.51.100.0/24']);

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), $path.'/192.0.2.0%2F24'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), $path));
    }

    public function test_it_parses_cluster_resources()
    {
        $this->fakeProxmox();
        $client = $this->client();

        $status = $client->cluster()->status();
        $this->assertTrue($status->isCluster());
        $this->assertSame('dc1', $status->clusterName);
        $this->assertSame(['pve1', 'pve2'], $status->nodes);

        $nodes = $client->nodes()->list();
        $this->assertSame(32, $nodes[0]->cpuCores);
        $this->assertTrue($nodes[0]->online);
        $this->assertFalse($nodes[1]->online);
        $this->assertNull($nodes[1]->cpuCores);

        $storages = $client->cluster()->storages();
        $this->assertSame(['images', 'rootdir'], $storages[1]->content);
        $this->assertTrue($storages[2]->shared);

        $bridges = $client->nodes()->bridges('pve1');
        $this->assertSame('vmbr0', $bridges[0]->name);
        $this->assertTrue($bridges[0]->vlanAware);
        $this->assertSame('Public', $bridges[0]->comments);
        $this->assertNull($bridges[1]->cidr);
    }

    public function test_it_detects_standalone_nodes()
    {
        $this->fakeProxmox(['*/cluster/status' => $this->proxmoxFixture('cluster-status-standalone')]);

        $this->assertFalse($this->client()->cluster()->status()->isCluster());
    }

    public function test_upids_are_parsed()
    {
        $upid = Upid::parse(self::UPID);

        $this->assertSame('pve1', $upid->node);
        $this->assertSame('qmclone', $upid->type);
        $this->assertSame('100', $upid->id);
    }

    public function test_task_waiter_polls_until_the_task_succeeds()
    {
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests()->fake([
            '*/tasks/*/status' => Http::sequence()
                ->push(['data' => ['status' => 'running']])
                ->push(['data' => ['status' => 'running']])
                ->push(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]),
        ]);

        (new TaskWaiter($this->client()))->wait(Upid::parse(self::UPID), pollSeconds: 2);

        Sleep::assertSleptTimes(2);
        Http::assertSentCount(3);
    }

    public function test_task_waiter_accepts_warnings_as_success()
    {
        Http::preventStrayRequests()->fake([
            '*/tasks/*/status' => Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'WARNINGS: 1']]),
        ]);

        (new TaskWaiter($this->client()))->wait(Upid::parse(self::UPID));

        $this->addToAssertionCount(1);
    }

    public function test_task_waiter_reports_failed_tasks()
    {
        Http::preventStrayRequests()->fake([
            '*/tasks/*/status' => Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'clone failed: no space left']]),
        ]);

        $this->expectException(ProxmoxTaskFailed::class);
        $this->expectExceptionMessage('clone failed: no space left');

        (new TaskWaiter($this->client()))->wait(Upid::parse(self::UPID));
    }

    public function test_task_waiter_times_out()
    {
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests()->fake([
            '*/tasks/*/status' => Http::response(['data' => ['status' => 'running']]),
        ]);

        $this->expectException(ProxmoxTaskFailed::class);
        $this->expectExceptionMessage('did not finish within 10 seconds');

        (new TaskWaiter($this->client()))->wait(Upid::parse(self::UPID), timeoutSeconds: 10, pollSeconds: 2);
    }
}

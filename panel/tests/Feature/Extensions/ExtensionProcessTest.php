<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use App\Domain\Extensions\DeviceConnection;
use App\Domain\Extensions\DeviceHandler;
use App\Domain\Extensions\DeviceTransport;
use App\Domain\Extensions\ExtensionFailure;
use App\Domain\Extensions\ExtensionManifest;
use App\Domain\Extensions\ExtensionProcess;
use App\Domain\Extensions\Observation;
use App\Domain\Extensions\RecordedDevice;
use App\Domain\Extensions\RequestRefused;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Extensions run in a process that can do nothing by itself (docs/adr/0109 §3). */
class ExtensionProcessTest extends TestCase
{
    private const string SAMPLE = __DIR__.'/../../Fixtures/extensions/sample';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->directory = sys_get_temp_dir().'/ext-'.bin2hex(random_bytes(6));
        File::copyDirectory(self::SAMPLE, $this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $change */
    private function manifest(array $change = []): ExtensionManifest
    {
        return ExtensionManifest::parse((string) json_encode([...json_decode(File::get(self::SAMPLE.'/extension.json'), true), ...$change]));
    }

    private function recorded(): RecordedDevice
    {
        return new RecordedDevice(json_decode(File::get(self::SAMPLE.'/recorded.json'), true));
    }

    /**
     * @param  array<string, mixed>  $change
     * @param  array<string, mixed>  $state
     */
    private function run_(string $body, array $change = [], ?RecordedDevice $device = null, array $state = []): Observation
    {
        File::put($this->directory.'/src/Extension.php', '<?php namespace Example\Sensors; use Proxmotion\Extension\{Device, DeviceExtension, Observation};
            final class Extension implements DeviceExtension { public function collect(Device $device): Observation { $found = new Observation; '.$body.' return $found; } }');

        return (new ExtensionProcess)->collect($this->directory, $this->manifest($change), $device ?? $this->recorded(), ['chassis' => '1'], $state);
    }

    /** @param  array<string, mixed>  $change */
    private function failure(string $body, array $change = [], ?RecordedDevice $device = null): ExtensionFailure
    {
        try {
            $this->run_($body, $change, $device);
        } catch (ExtensionFailure $e) {
            return $e;
        }
        $this->fail('The extension should have failed.');
    }

    public function test_kernel_isolation_applies_even_without_php_function_restrictions(): void
    {
        $outside = $this->directory.'-outside';
        File::put($outside, 'private-test-marker');
        File::put($this->directory.'/readable.txt', 'package-marker');

        try {
            $code = <<<'PHP'
                $source = $argv[1];
                $outside = $argv[2];
                $inside = new SplFileObject($source.'/readable.txt');
                try {
                    new SplFileObject($outside);
                    $classDenied = false;
                } catch (Throwable) {
                    $classDenied = true;
                }
                $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
                $process = @proc_open([PHP_BINARY, '-n', '-r', 'echo 1;'], [1 => ['pipe', 'w']], $pipes);
                if (is_resource($process)) {
                    fclose($pipes[1]);
                    proc_close($process);
                }
                echo json_encode([
                    'inside' => $inside->fgets(),
                    'class_denied' => $classDenied,
                    'outside_denied' => @file_get_contents($outside) === false,
                    'write_denied' => @file_put_contents($source.'/readable.txt', 'changed') === false,
                    'socket_denied' => $socket === false,
                    'process_denied' => $process === false,
                ], JSON_THROW_ON_ERROR);
                PHP;
            $process = new Process([
                '/usr/bin/python3', '-I', '-B', resource_path('extensions/isolate.py'),
                $this->directory, PHP_BINARY, '-n', '-r', $code, '--', $this->directory, $outside,
            ]);
            $process->mustRun();
            $this->assertSame([
                'inside' => 'package-marker', 'class_denied' => true, 'outside_denied' => true,
                'write_denied' => true, 'socket_denied' => true, 'process_denied' => true,
            ], json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR));
            $this->assertSame('package-marker', File::get($this->directory.'/readable.txt'));
        } finally {
            File::delete($outside);
        }
    }

    public function test_kernel_launcher_fails_closed_when_the_source_is_missing(): void
    {
        $process = new Process([
            '/usr/bin/python3', '-I', '-B', resource_path('extensions/isolate.py'),
            $this->directory.'/missing', PHP_BINARY, '-n', '-r', 'echo "executed";',
        ]);
        $process->run();
        $this->assertSame(126, $process->getExitCode());
        $this->assertSame('', $process->getOutput());
    }

    public function test_the_event_log_is_optional_limited_and_checked(): void
    {
        $this->assertNull($this->run_('')->events);
        $this->assertSame([], $this->run_('$found->eventLog();')->events);
        $events = $this->run_('$found->event("critical", "Fan 1\n failed", 1766966400)->event("info", "Log cleared", 12); for ($i = 0; $i < 60; $i++) { $found->event("warning", "Old $i"); }')->events ?? [];
        $this->assertCount(50, $events);
        $this->assertSame(1766966400, $events[0]['time']);
        $this->assertStringStartsWith('Fan 1', $events[0]['message']);
        $this->assertNull($events[1]['time']);
        foreach (['event("bad", "x")', 'event("info", "")'] as $wrong) {
            $this->assertSame(ExtensionFailure::CRASHED, $this->failure('$found->'.$wrong.';')->kind);
        }
    }

    public function test_it_reads_a_device_and_remembers(): void
    {
        $device = $this->recorded();
        $found = (new ExtensionProcess)->collect($this->directory, $this->manifest(), $device, ['chassis' => '1'], ['readings' => 4]);

        $this->assertSame(['vendor' => 'Example', 'model' => 'X1', 'serial' => 'SN-0001'], $found->device);
        $this->assertSame(['ok', 'critical', 'unknown'], array_column($found->components, 'health'));
        $this->assertSame([24.0, 91.5], array_column($found->metrics, 'value'), 'A sensor without a reading is not 0.');
        $this->assertSame(['readings' => 5], $found->state);
        $this->assertSame(['GET /redfish/v1/Chassis/1', 'GET /redfish/v1/Chassis/1/Thermal'], $device->sent);
    }

    /** @return array<string, array{string}> */
    public static function escapes(): array
    {
        return [
            'commands' => ['shell_exec("id");'], 'processes' => ['proc_open("id", [], $p);'], 'files' => ['file_get_contents("/etc/passwd");'],
            'sockets' => ['stream_socket_client("tcp://192.0.2.1:80");'], 'curl' => ['curl_init();'], 'names' => ['gethostbyname("example.com");'],
            'environment' => ['getenv("APP_KEY");'], 'settings of PHP' => ['ini_set("open_basedir", "/");'], 'loading code' => ['dl("curl.so");'],
            'mail' => ['mail("a@example.com", "", "");'], 'a file object' => ['new \SplFileObject("/etc/passwd");'], 'the environment of the process' => ['new \SplFileObject("/proc/self/environ");'],
            'an address' => ['new \SplFileObject("http://192.0.2.1/");'], 'the panel' => ['new \SplFileObject("'.dirname(__DIR__, 3).'/composer.json");'],
            'a directory' => ['new \DirectoryIterator("/");'], 'the runtime' => ['new \SplFileObject("'.dirname(__DIR__, 3).'/resources/extensions/runtime.php", "a");'], 'other code' => ['require "/etc/passwd";'], 'deleting' => ['unlink(__FILE__);'],
        ];
    }

    #[DataProvider('escapes')]
    public function test_the_process_reaches_nothing_else(string $code): void
    {
        $failure = $this->failure($code);
        $this->assertSame(ExtensionFailure::CRASHED, $failure->kind);
        $this->assertMatchesRegularExpression('/undefined function|open_basedir|no suitable wrapper|allow_url|not within|Failed opening required/i', $failure->getMessage());
        $this->assertFileExists($this->directory.'/src/Extension.php');
    }

    public function test_it_knows_no_secret_and_no_environment(): void
    {
        $found = $this->run_('$found->remember(["env" => $_ENV, "names" => array_keys($_SERVER), "settings" => $device->settings]);');
        $this->assertSame([], $found->state['env']);
        $this->assertSame([], array_intersect($found->state['names'], ['APP_KEY', 'DB_PASSWORD', 'PATH', 'HOME']));
        $this->assertSame(['chassis' => '1'], $found->state['settings']);
    }

    public function test_only_requests_of_the_manifest_leave_the_panel(): void
    {
        $device = $this->recorded();
        foreach (['$device->get("/api/other");', '$device->get("/redfish/v1/../../etc");', '$device->get("/redfish/v1/%2e%2e/x");', '$device->get("//192.0.2.9/redfish/v1/x");', '$device->post("/redfish/v1/Systems/1/Actions/Reset");', '$device->get("/redfish/v1/x?a=1");'] as $code) {
            $failure = $this->failure($code, device: $device);
            $this->assertSame(ExtensionFailure::FAILED, $failure->kind);
            $this->assertStringContainsString('manifest does not list', $failure->getMessage());
        }
        $this->assertSame([], $device->sent);
    }

    public function test_failures_say_what_happened(): void
    {
        $gone = new RecordedDevice(['GET /redfish/v1/Chassis/1' => null]);
        $this->assertSame(ExtensionFailure::UNREACHABLE, $this->failure('$device->json("/redfish/v1/Chassis/1");', device: $gone)->kind);
        $denied = new RecordedDevice(['GET /redfish/v1/Chassis/1' => ['status' => 401]]);
        $this->assertSame(ExtensionFailure::DENIED, $this->failure('$device->json("/redfish/v1/Chassis/1");', device: $denied)->kind);

        $crash = $this->failure('throw new \LogicException("broken\nhere");');
        $this->assertSame('LogicException: broken here (src/Extension.php:2)', $crash->getMessage());
        $this->assertStringContainsString('syntax error', $this->failure('$x = ;')->getMessage());
        $this->assertStringContainsString('memory size', $this->failure('$x = []; while (true) { $x[] = str_repeat("x", 100000); }')->getMessage());
        $this->assertStringContainsString('ended without', $this->failure('exit(0);')->getMessage());
        $started = microtime(true);
        $this->assertStringContainsString('took too long', $this->failure('while (true) {}', ['timeout_seconds' => 5])->getMessage());
        $this->assertLessThan(8, microtime(true) - $started);
        $this->assertStringContainsString('more than 300 requests', $this->failure('while (true) { $device->get("/redfish/v1/x"); }')->getMessage());
    }

    public function test_a_slow_device_is_not_the_extension_s_fault(): void
    {
        $slow = new class implements DeviceTransport
        {
            public function send(string $method, string $target, array $headers, string $body, int $seconds = 20): array
            {
                usleep(5_100_000);

                return ['status' => 200, 'headers' => [], 'body' => ''];
            }
        };
        File::put($this->directory.'/src/Extension.php', '<?php namespace Example\Sensors; use Proxmotion\Extension\{Device, DeviceExtension, Observation};
            final class Extension implements DeviceExtension { public function collect(Device $device): Observation { $device->get("/redfish/v1/x"); return new Observation; } }');
        try {
            (new ExtensionProcess)->collect($this->directory, $this->manifest(['timeout_seconds' => 5]), $slow);
            $this->fail('It should have been too slow.');
        } catch (ExtensionFailure $e) {
            $this->assertSame(ExtensionFailure::UNREACHABLE, $e->kind);
        }
    }

    public function test_an_extension_may_wait_longer_for_one_answer_but_never_past_its_own_time(): void
    {
        $device = new class implements DeviceTransport
        {
            /** @var list<int> */
            public array $seconds = [];

            public function send(string $method, string $target, array $headers, string $body, int $seconds = 20): array
            {
                $this->seconds[] = $seconds;

                return ['status' => 200, 'headers' => [], 'body' => ''];
            }
        };
        File::put($this->directory.'/src/Extension.php', '<?php namespace Example\Sensors; use Proxmotion\Extension\{Device, DeviceExtension, Observation};
            final class Extension implements DeviceExtension { public function collect(Device $device): Observation {
                $device->get("/redfish/v1/x"); $device->get("/redfish/v1/x", [], 45); $device->get("/redfish/v1/x", [], 900); $device->get("/redfish/v1/x", [], -1); return new Observation; } }');
        (new ExtensionProcess)->collect($this->directory, $this->manifest(['timeout_seconds' => 180]), $device);
        $this->assertSame([20, 45, 120, 1], $device->seconds);

        $device->seconds = [];
        (new ExtensionProcess)->collect($this->directory, $this->manifest(['timeout_seconds' => 10]), $device);
        $this->assertLessThanOrEqual(10, max($device->seconds));
    }

    public function test_what_it_prints_does_not_disturb_and_its_answer_is_checked(): void
    {
        $this->assertSame([1.0], array_column($this->run_('echo "{\"result\":{}}\n"; $found->metric("a", "A", 1, "watt");')->metrics, 'value'));
        foreach ([
            '$found->metric("a", "A", 1, "miles");', '$found->metric("A b", "A", 1, "watt");', '$found->metric("a", "A", 1, "watt")->metric("a", "A", 2, "watt");',
            '$found->metric("a", "A", 1, "watt", "nothing");', '$found->component("engine", "a", "A", "ok");', '$found->component("fan", "a", "A", "great");',
            'for ($i = 0; $i < 501; $i++) { $found->metric("a{$i}", "A", 1, "watt"); }', '$found->remember(["x" => str_repeat("x", 70000)]);',
        ] as $code) {
            $this->assertSame(ExtensionFailure::CRASHED, $this->failure($code)->kind, $code);
        }
    }

    public function test_the_panel_adds_the_credentials_to_requests_for_this_device_only(): void
    {
        Http::fake(['https://192.0.2.10/login' => Http::response('ok', 200, ['Set-Cookie' => 'sid=1'])]);
        $manifest = $this->manifest(['requests' => ['POST /login'], 'connection' => ['scheme' => 'https', 'port' => 443, 'auth' => 'custom']]);
        $device = new DeviceConnection($manifest, '192.0.2.10', 443, 'reader', 'p"ä s&');
        File::put($this->directory.'/src/Extension.php', '<?php namespace Example\Sensors; use Proxmotion\Extension\{Device, DeviceExtension, Observation};
            final class Extension implements DeviceExtension { public function collect(Device $device): Observation {
                $body = json_encode(["user" => Device::secret("username", "json"), "password" => Device::secret("password", "json")])."&p=".Device::secret("password", "base64form");
                $answer = $device->post("/login", $body, ["Content-Type" => "application/json"]);
                return (new Observation)->remember(["body" => $body, "cookie" => $answer->headers["set-cookie"]]); } }');
        $found = (new ExtensionProcess)->collect($this->directory, $manifest, $device);

        $this->assertStringNotContainsString('p"', $found->state['body']);
        $this->assertSame('sid=1', $found->state['cookie']);
        Http::assertSent(fn (Request $request): bool => $request->body() === '{"user":"reader","password":"p\"ä s&"}&p='.rawurlencode(base64_encode('p"ä s&')) && $request->hasHeader('Content-Type', 'application/json'));

        // The panel itself and the network's metadata services are no devices.
        foreach (['127.0.0.1', '169.254.169.254', '::1'] as $host) {
            try {
                (new ExtensionProcess)->collect($this->directory, $manifest, new DeviceConnection($manifest, $host, 443));
                $this->fail($host);
            } catch (ExtensionFailure $e) {
                $this->assertSame(ExtensionFailure::UNREACHABLE, $e->kind);
            }
        }
        Http::assertSentCount(1);
    }

    public function test_a_page_of_the_device_may_be_named_as_the_referer(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $manifest = $this->manifest(['requests' => ['GET /data'], 'connection' => ['scheme' => 'https', 'port' => 443, 'auth' => 'custom']]);
        $transport = fn (int $port): DeviceConnection => new DeviceConnection($manifest, '192.0.2.10', $port, 'reader', 'secret');

        $transport(443)->send('GET', '/data', ['Referer' => '/designs/index.php', 'ST2' => 'token'], '');
        $transport(8443)->send('GET', '/data', ['Referer' => '/designs/index.php'], '');
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Referer', 'https://192.0.2.10/designs/index.php') && $request->hasHeader('ST2', 'token'));
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Referer', 'https://192.0.2.10:8443/designs/index.php'));

        foreach (['https://example.com/', '//example.com/', '/{{password|raw}}', 'designs'] as $referer) {
            try {
                $transport(443)->send('GET', '/data', ['Referer' => $referer], '');
                $this->fail($referer);
            } catch (RequestRefused $e) {
                $this->assertStringContainsString('only a path', $e->getMessage());
            }
        }
        Http::assertSentCount(2);
    }

    public function test_a_device_is_known_by_its_key(): void
    {
        $process = proc_open([PHP_BINARY, __DIR__.'/../../Fixtures/extensions/tls-device.php'], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        try {
            [$port, $key] = explode(' ', trim((string) fgets($pipes[1])));
            $send = fn (?string $key, string $path = '/', array $options = []): array => (function () use ($port, $key, $path, $options): array {
                $handler = new DeviceHandler('127.0.0.1', (int) $port, '127.0.0.1', $key, 10);
                $response = $handler(new Psr7Request('POST', "https://127.0.0.1:{$port}{$path}", ['Content-Length' => '3', 'X-Auth-Token' => 'abc'], 'a=1'), $options)->wait();

                return [$response->getStatusCode(), $response->getHeaderLine('X-Seen'), (string) $response->getBody()];
            })();
            $refused = function (?string $key, string $path = '/') use ($send): string {
                try {
                    $send($key, $path);
                } catch (RequestRefused $e) {
                    return $e->getMessage();
                }

                return 'sent';
            };

            $this->assertSame([200, 'POST / abc', 'a=1'], $send($key));
            $this->assertStringContainsString('another TLS key', $refused('sha256//'.base64_encode(str_repeat('x', 32))));
            $this->assertStringContainsString('not trusted', $refused(null));
            $this->assertStringContainsString('4 MB', $refused($key, '/large'));
            $this->assertSame(302, $send($key, '/moved')[0]);
            $this->assertSame(200, $send($key, '/digest', ['curl' => [CURLOPT_HTTPAUTH => CURLAUTH_DIGEST, CURLOPT_USERPWD => 'reader:secret']])[0]);
        } finally {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }

    public function test_a_device_that_prefers_a_weak_dh_group_can_be_read(): void
    {
        $process = proc_open([PHP_BINARY, __DIR__.'/../../Fixtures/extensions/tls-device.php', 'weak'], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        try {
            [$port, $key] = explode(' ', trim((string) fgets($pipes[1])));
            $response = (new DeviceHandler('127.0.0.1', (int) $port, '127.0.0.1', $key, 10))(new Psr7Request('GET', "https://127.0.0.1:{$port}/"), [])->wait();
            $this->assertSame(200, $response->getStatusCode());
        } finally {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }

    public function test_authors_check_an_extension(): void
    {
        $this->artisan('extensions:check', ['path' => base_path('no-such-extension')])->expectsOutputToContain('no directory with an extension.json')->assertFailed();
        $this->artisan('extensions:check', ['path' => self::SAMPLE, '--recorded' => self::SAMPLE.'/recorded.json'])
            ->expectsOutputToContain('the manifest is valid')->expectsOutputToContain('91.5 celsius')->assertSuccessful();
        File::put($this->directory.'/extension.json', '{"format": 2}');
        $this->artisan('extensions:check', ['path' => $this->directory])->expectsOutputToContain('format must be 1.')->assertFailed();
    }
}

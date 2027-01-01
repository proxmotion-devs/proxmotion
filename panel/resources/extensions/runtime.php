<?php

/*
 * What runs inside the separate process of an extension (docs/adr/0109). It holds
 * the SDK (docs/guides/extensions.md) and talks to the panel in lines of JSON.
 * Only functions of ExtensionProcess::FUNCTIONS exist here, on PHP 8.3 and later.
 */

declare(strict_types=1);

namespace Proxmotion\Extension;

use JsonException;
use RuntimeException;
use Throwable;

interface ModuleExtension
{
    public function handle(Panel $panel, ModuleRequest $request): ModuleResponse;
}

final readonly class ModuleRequest
{
    /** @param array<string, string> $params */
    public function __construct(public string $name, public string $method, public array $params, public mixed $body) {}
}

final readonly class ModuleResponse
{
    public function __construct(public mixed $data, public int $status = 200) {}
}

final readonly class Panel
{
    public Store $store;

    public function __construct()
    {
        $this->store = new Store;
    }

    public function feed(string $name): mixed
    {
        return Channel::call('feed', ['name' => $name]);
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function servers(array $filters = [], int $page = 1): array
    {
        return Channel::call('servers', ['filters' => $filters, 'page' => $page]);
    }

    /** @return list<array<string, mixed>> */
    public function events(string $server, int $page = 1): array
    {
        return Channel::call('events', ['uuid' => $server, 'page' => $page]);
    }

    public function notice(string $code): bool
    {
        return Channel::call('notice', ['code' => $code]);
    }

    /** @return array<string, mixed>|null */
    public function server(string $uuid): ?array
    {
        return Channel::call('server', ['uuid' => $uuid]);
    }

    /** @return list<array<string, mixed>> */
    public function nodes(): array
    {
        return Channel::call('nodes');
    }

    /** @return list<array<string, mixed>> */
    public function clusters(): array
    {
        return Channel::call('clusters');
    }

    /** @return list<array<string, mixed>> */
    public function locations(): array
    {
        return Channel::call('locations');
    }

    /** @return array{name: string, locale: string, permissions: list<string>} */
    public function user(): array
    {
        return Channel::call('user');
    }
}

final class Store
{
    public function version(): int
    {
        return Channel::call('store.version');
    }

    /** @param array<string,mixed> $defaults */
    public function migrate(int $from, array $defaults): bool
    {
        return Channel::call('store.migrate', ['from' => $from, 'defaults' => $defaults]);
    }

    public function get(string $key): mixed
    {
        return Channel::call('store.get', ['key' => $key]);
    }

    public function put(string $key, mixed $value): void
    {
        Channel::call('store.put', ['key' => $key, 'value' => $value]);
    }

    public function delete(string $key): void
    {
        Channel::call('store.delete', ['key' => $key]);
    }

    /** @return list<string> */
    public function list(): array
    {
        return Channel::call('store.list');
    }
}

/** What every device extension implements. */
interface DeviceExtension
{
    /** Read the device once. Called again every interval with the state returned last. */
    public function collect(Device $device): Observation;
}

/** The device did not answer; the panel shows it as unreachable. */
final class DeviceUnreachable extends RuntimeException {}

/** The device refused the user name or password. */
final class AccessDenied extends RuntimeException {}

/** Anything else worth telling the administrator, in one English sentence. */
final class CollectFailed extends RuntimeException {}

final class Response
{
    /** @param array<string, string> $headers lower-case names */
    public function __construct(public readonly int $status, public readonly array $headers, public readonly string $body) {}

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** @return array<mixed> */
    public function json(): array
    {
        try {
            $data = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }

        return is_array($data) ? $data : throw new CollectFailed('The device gave an answer that is not JSON.');
    }
}

final class Device
{
    /**
     * @param  array<string, mixed>  $settings  what the administrator entered, without secrets
     * @param  array<string, mixed>  $state  what the last collect() returned
     */
    public function __construct(public readonly array $settings, public readonly array $state, public readonly int $now) {}

    /**
     * @param  array<string, string>  $headers
     * @param  int  $seconds  how long to wait for the answer, at most 120
     */
    public function get(string $path, array $headers = [], int $seconds = 20): Response
    {
        return $this->send('GET', $path, $headers, '', $seconds);
    }

    /**
     * Get JSON: null when the device has no such resource.
     *
     * @return array<mixed>|null
     */
    public function json(string $path): ?array
    {
        $response = $this->get($path, ['Accept' => 'application/json']);

        return match (true) {
            $response->ok() => $response->json(),
            $response->status === 404 => null,
            default => throw new CollectFailed("The device answered with HTTP {$response->status}."),
        };
    }

    /** @param array<string, string> $headers */
    public function post(string $path, string $body = '', array $headers = []): Response
    {
        return $this->send('POST', $path, $headers, $body);
    }

    /**
     * A placeholder the panel replaces with the real value when it sends the
     * request. It works in header values and bodies.
     *
     * @param  'username'|'password'  $name
     * @param  'raw'|'json'|'form'|'base64'|'base64form'  $as
     */
    public static function secret(string $name, string $as = 'raw'): string
    {
        return '{{'.$name.'|'.$as.'}}';
    }

    /** @param array<string, string> $headers */
    private function send(string $method, string $path, array $headers, string $body = '', int $seconds = 20): Response
    {
        $answer = Channel::ask(['request' => ['method' => $method, 'path' => $path, 'headers' => (object) $headers, 'body' => base64_encode($body), 'seconds' => $seconds]]);
        if (isset($answer['refused'])) {
            throw new CollectFailed((string) $answer['refused']);
        }
        if (isset($answer['unreachable'])) {
            throw new DeviceUnreachable((string) $answer['unreachable']);
        }
        if ($answer['status'] === 401 || $answer['status'] === 403) {
            throw new AccessDenied("The device answered with HTTP {$answer['status']}.");
        }

        return new Response($answer['status'], $answer['headers'], (string) base64_decode($answer['body'], true));
    }
}

/** What one reading found. Labels are English; the extension's lang/ files translate them. */
final class Observation
{
    /** @var array<string, string> */
    private array $device = [];

    /** @var list<array<string, mixed>> */
    private array $metrics = [];

    /** @var list<array<string, mixed>> */
    private array $components = [];

    /** @var array<string, mixed> */
    private array $state = [];

    /** @var list<array<string, mixed>>|null */
    private ?array $events = null;

    /** Who the device is; the serial number tells the panel when it was replaced. */
    public function device(?string $vendor = null, ?string $model = null, ?string $serial = null, ?string $firmware = null, ?string $name = null): self
    {
        $this->device = array_filter(['vendor' => $vendor, 'model' => $model, 'serial' => $serial, 'firmware' => $firmware, 'name' => $name], fn (?string $value): bool => $value !== null && $value !== '');

        return $this;
    }

    /** A measured value. Leave out what the device does not report: never send 0 for it. */
    public function metric(string $key, string $label, int|float $value, string $unit, ?string $component = null): self
    {
        $this->metrics[] = ['key' => $key, 'label' => $label, 'value' => $value, 'unit' => $unit, 'component' => $component];

        return $this;
    }

    /**
     * A part of the device and its health.
     *
     * @param  'ok'|'warning'|'critical'|'unknown'  $health
     * @param  array<string, string|int|float|bool>  $details  English label => value
     * @param  string|null  $problem  one English sentence for the administrator
     */
    public function component(string $kind, string $id, string $label, string $health, array $details = [], ?string $problem = null): self
    {
        $this->components[] = ['kind' => $kind, 'id' => $id, 'label' => $label, 'health' => $health, 'details' => (object) $details, 'problem' => $problem];

        return $this;
    }

    /**
     * The device keeps an event log that was read. Without this call the panel shows
     * no log at all; without events after it, an empty one.
     */
    public function eventLog(): self
    {
        $this->events ??= [];

        return $this;
    }

    /**
     * An entry of the device's own event log, the newest first; the panel keeps 50.
     *
     * @param  'info'|'warning'|'critical'  $severity
     * @param  string  $message  in the words of the device
     * @param  int|null  $time  Unix time, null when the device gives none
     */
    public function event(string $severity, string $message, ?int $time = null): self
    {
        $this->events[] = ['severity' => $severity, 'message' => $message, 'time' => $time];

        return $this;
    }

    /** @param array<string, mixed> $state kept until the next reading, at most 64 KB */
    public function remember(array $state): self
    {
        $this->state = $state;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['device' => (object) $this->device, 'metrics' => $this->metrics, 'components' => $this->components, 'state' => (object) $this->state, 'events' => $this->events];
    }
}

/** @internal */
final class Channel
{
    /** @param array<string, mixed> $arguments */
    public static function call(string $method, array $arguments = []): mixed
    {
        return self::ask(['call' => ['method' => $method, ...$arguments]])['data'];
    }

    /** @param array<string, mixed> $message */
    public static function send(array $message): void
    {
        fwrite(STDOUT, json_encode($message, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        fflush(STDOUT);
    }

    /** @return array<string, mixed> */
    public static function read(): array
    {
        $line = fgets(STDIN);
        if ($line === false) {
            exit(1);
        }

        return json_decode($line, true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    public static function ask(array $message): array
    {
        self::send($message);

        return self::read();
    }
}

(static function (): void {
    // Whatever an extension prints is dropped: the output belongs to the protocol.
    ob_start(static fn (): string => '', 4096);
    $start = Channel::read();
    spl_autoload_register(static function (string $class) use ($start): void {
        $prefix = $start['namespace'].'\\';
        if (str_starts_with($class, $prefix) && preg_match('/\A[A-Za-z0-9_\\\\]+\z/', $class) === 1) {
            $file = $start['directory'].'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (in_array($file, $start['files'], true)) {
                require $file;
            }
        }
    });
    try {
        $class = $start['namespace'].'\\Extension';
        $extension = new $class;
        if (isset($start['module'])) {
            if (! $extension instanceof ModuleExtension) {
                exit(1);
            }
            $response = $extension->handle(new Panel, new ModuleRequest(...$start['module']));
            Channel::send(['result' => ['status' => $response->status, 'data' => $response->data]]);

            return;
        }
        if (! $extension instanceof DeviceExtension) {
            throw new CollectFailed('The extension has no class Extension that implements DeviceExtension.');
        }
        $result = $extension->collect(new Device($start['settings'], $start['state'], $start['now']));
        Channel::send(['result' => $result->toArray()]);
    } catch (DeviceUnreachable $e) {
        Channel::send(['error' => 'unreachable', 'message' => $e->getMessage()]);
    } catch (AccessDenied $e) {
        Channel::send(['error' => 'denied', 'message' => $e->getMessage()]);
    } catch (CollectFailed $e) {
        Channel::send(['error' => 'failed', 'message' => $e->getMessage()]);
    } catch (Throwable $e) {
        $file = str_replace($start['directory'].'/', '', $e->getFile());
        Channel::send(['error' => 'crashed', 'message' => $e::class.': '.$e->getMessage()." ({$file}:{$e->getLine()})"]);
    }
})();

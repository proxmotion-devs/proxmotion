<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

/**
 * extension.json: who made an extension, what it needs and what it may do
 * (docs/adr/0109 §2, docs/guides/extensions.md).
 */
final readonly class ExtensionManifest
{
    public const string API = '1.0';

    public const string FILE = 'extension.json';

    public const array SETTING_TYPES = ['text', 'number', 'boolean', 'select'];

    public const array AUTH = ['none', 'basic', 'digest', 'custom'];

    /**
     * @param  array<string, string>  $description  by language
     * @param  list<AllowedRequest>  $requests
     * @param  list<array{key: string, type: string, label: array<string, string>, required: bool, default: string|int|float|bool|null, options: list<string>}>  $settings
     */
    private function __construct(
        public string $id,
        public string $name,
        public string $version,
        public string $publisher,
        public string $api,
        public string $namespace,
        public array $description,
        public string $scheme,
        public int $port,
        public string $auth,
        public array $requests,
        public array $settings,
        public int $intervalSeconds,
        public int $timeoutSeconds,
    ) {}

    /** @throws InvalidExtension */
    public static function parse(string $json): self
    {
        $data = strlen($json) <= 262144 ? json_decode($json, true, 16) : null;
        if (! is_array($data)) {
            throw new InvalidExtension([self::FILE.' is not valid JSON.']);
        }

        $problems = [];
        $check = function (bool $ok, string $problem) use (&$problems): void {
            if (! $ok) {
                $problems[] = $problem;
            }
        };
        $text = fn (string $key, string $pattern): bool => is_string($data[$key] ?? null) && preg_match($pattern, $data[$key]) === 1;

        $unknown = array_diff(array_keys($data), ['format', 'id', 'name', 'version', 'publisher', 'api', 'namespace', 'description', 'connection', 'requests', 'settings', 'interval_seconds', 'timeout_seconds']);
        $check($unknown === [], 'Unknown keys: '.implode(', ', $unknown).'.');
        $check(($data['format'] ?? null) === 1, 'format must be 1.');
        $check($text('id', '/\A[a-z][a-z0-9-]{1,62}\z/'), 'id must be lower-case letters, digits and hyphens.');
        $check($text('name', '/\A[^\x00-\x1F\x7F<>]{1,80}\z/u'), 'name must be a text of at most 80 characters.');
        $check($text('version', '/\A\d{1,5}\.\d{1,5}\.\d{1,5}(?:-(?:beta|rc)\.\d{1,5})?\z/'), 'version must look like 1.2.3 or 1.2.3-beta.1.');
        $check($text('publisher', '/\A[a-z][a-z0-9-]{0,62}\z/'), 'publisher must be lower-case letters, digits and hyphens.');
        $check($text('api', '/\A\d{1,3}\.\d{1,3}\z/'), 'api must name the version of the extension API, like 1.0.');
        $check($text('namespace', '/\A[A-Z][A-Za-z0-9]*(?:\\\\[A-Z][A-Za-z0-9]*)+\z/') && ! str_starts_with($data['namespace'], 'Proxmotion\\Extension'), 'namespace must have at least two parts, like Example\\Sensors.');
        $check(self::texts($data['description'] ?? null, 500), 'description must give an English text (en), other languages are optional.');

        $connection = is_array($data['connection'] ?? null) ? $data['connection'] : [];
        $port = $connection['port'] ?? null;
        $check(array_diff(array_keys($connection), ['scheme', 'port', 'auth']) === [] && in_array($connection['scheme'] ?? null, ['https', 'http'], true)
            && is_int($port) && $port >= 1 && $port <= 65535 && in_array($connection['auth'] ?? null, self::AUTH, true),
            'connection needs scheme (https or http), port and auth ('.implode(', ', self::AUTH).').');

        $requests = [];
        $rules = $data['requests'] ?? null;
        $check(is_array($rules) && array_is_list($rules) && $rules !== [] && count($rules) <= 50, 'requests must list 1 to 50 requests.');
        foreach (is_array($rules) ? $rules : [] as $rule) {
            $request = is_string($rule) ? AllowedRequest::parse($rule) : null;
            $check($request !== null, 'Not an allowed request: '.(is_string($rule) ? $rule : gettype($rule)).'. Write GET or POST and a path; only GET may contain *.');
            if ($request !== null) {
                $requests[] = $request;
            }
        }

        $settings = [];
        $fields = $data['settings'] ?? [];
        $check(is_array($fields) && array_is_list($fields) && count($fields) <= 20, 'settings must be a list of at most 20 fields.');
        foreach (is_array($fields) ? $fields : [] as $field) {
            $setting = is_array($field) ? self::setting($field) : null;
            $check($setting !== null && ! in_array($setting['key'], array_column($settings, 'key'), true), 'Invalid or repeated setting: '.(is_array($field) && is_string($field['key'] ?? null) ? $field['key'] : '?').'.');
            if ($setting !== null) {
                $settings[] = $setting;
            }
        }

        $interval = $data['interval_seconds'] ?? 300;
        $timeout = $data['timeout_seconds'] ?? 60;
        $check(is_int($interval) && $interval >= 60 && $interval <= 86400, 'interval_seconds must be between 60 and 86400.');
        $check(is_int($timeout) && $timeout >= 5 && $timeout <= 300, 'timeout_seconds must be between 5 and 300.');

        if ($problems !== []) {
            throw new InvalidExtension($problems);
        }

        return new self($data['id'], $data['name'], $data['version'], $data['publisher'], $data['api'], $data['namespace'], $data['description'],
            $connection['scheme'], $port, $connection['auth'], $requests, $settings, $interval, $timeout);
    }

    /** Whether this panel speaks the extension's API: the same major version, not a newer minor one. */
    public function isSupported(): bool
    {
        [$major, $minor] = array_map(intval(...), explode('.', $this->api));
        [$ours, $newest] = array_map(intval(...), explode('.', self::API));

        return $major === $ours && $minor <= $newest;
    }

    public function allows(string $method, string $target): bool
    {
        return array_any($this->requests, fn (AllowedRequest $request): bool => $request->allows($method, $target));
    }

    /** @phpstan-assert-if-true array<string, string> $texts */
    private static function texts(mixed $texts, int $length): bool
    {
        return is_array($texts) && isset($texts['en']) && count($texts) <= 20
            && array_all($texts, fn (mixed $text, int|string $language): bool => is_string($text) && trim($text) !== '' && mb_strlen($text) <= $length && preg_match('/\A[a-z]{2}\z/', (string) $language) === 1);
    }

    /**
     * @param  array<mixed>  $field
     * @return array{key: string, type: string, label: array<string, string>, required: bool, default: string|int|float|bool|null, options: list<string>}|null
     */
    private static function setting(array $field): ?array
    {
        $key = $field['key'] ?? null;
        $type = $field['type'] ?? null;
        $label = $field['label'] ?? null;
        $required = $field['required'] ?? false;
        $default = $field['default'] ?? null;
        $options = $field['options'] ?? [];
        if (array_diff(array_keys($field), ['key', 'type', 'label', 'required', 'default', 'options']) !== []
            || ! is_string($key) || preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $key) !== 1 || in_array($key, ['username', 'password'], true)
            || ! in_array($type, self::SETTING_TYPES, true) || ! self::texts($label, 80) || ! is_bool($required)
            || ! is_array($options) || ! array_is_list($options) || count($options) > 50 || ($type === 'select') !== ($options !== [])) {
            return null;
        }
        $names = array_values(array_filter($options, fn (mixed $option): bool => is_string($option) && $option !== '' && strlen($option) <= 80));
        $fits = $default === null || match ($type) {
            'number' => is_int($default) || is_float($default),
            'boolean' => is_bool($default),
            'select' => in_array($default, $names, true),
            default => is_string($default) && strlen($default) <= 255,
        };

        return $names === $options && $fits ? ['key' => $key, 'type' => $type, 'label' => $label, 'required' => $required, 'default' => $default, 'options' => $names] : null;
    }
}

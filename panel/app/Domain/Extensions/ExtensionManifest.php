<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Domain\Apps\VersionRange;

/**
 * extension.json: who made an extension, what it needs and what it may do
 * (docs/adr/0109 §2, docs/guides/extensions.md).
 */
final readonly class ExtensionManifest
{
    public const string API = '1.1';

    public const string FILE = 'extension.json';

    public const array CATEGORIES = ['hardware', 'storage', 'power', 'network', 'other'];

    public const array SETTING_TYPES = ['text', 'number', 'boolean', 'select'];

    public const array AUTH = ['none', 'basic', 'digest', 'custom'];

    /**
     * @param  array<string, string>  $description  by language
     * @param  array<string, string>  $notes  what this version changes, by language
     * @param  array<string, string>  $dependencies  version ranges by extension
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
        public string $category,
        public ?string $homepage,
        public array $notes,
        public ?string $panel,
        public array $dependencies,
        public ?string $scheme,
        public ?int $port,
        public ?string $auth,
        public array $requests,
        public array $settings,
        public int $intervalSeconds,
        public int $timeoutSeconds,
        public ?ModuleManifest $module,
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

        $unknown = array_diff(array_keys($data), ['format', 'id', 'name', 'version', 'publisher', 'api', 'namespace', 'description', 'category', 'homepage', 'notes', 'panel', 'dependencies', 'connection', 'requests', 'settings', 'interval_seconds', 'timeout_seconds', 'module']);
        $check($unknown === [], 'Unknown keys: '.implode(', ', $unknown).'.');
        $check(($data['format'] ?? null) === 1, 'format must be 1.');
        $check($text('id', '/\A[a-z][a-z0-9-]{1,62}\z/'), 'id must be lower-case letters, digits and hyphens.');
        $check($text('name', '/\A[^\x00-\x1F\x7F<>]{1,80}\z/u'), 'name must be a text of at most 80 characters.');
        $check($text('version', '/\A\d{1,5}\.\d{1,5}\.\d{1,5}(?:-(?:beta|rc)\.\d{1,5})?\z/'), 'version must look like 1.2.3 or 1.2.3-beta.1.');
        $check($text('publisher', '/\A[a-z][a-z0-9-]{0,62}\z/'), 'publisher must be lower-case letters, digits and hyphens.');
        $check($text('api', '/\A\d{1,3}\.\d{1,3}\z/'), 'api must name the version of the extension API, like 1.0.');
        $check($text('namespace', '/\A[A-Z][A-Za-z0-9]*(?:\\\\[A-Z][A-Za-z0-9]*)+\z/') && ! str_starts_with($data['namespace'], 'Proxmotion\\Extension'), 'namespace must have at least two parts, like Example\\Sensors.');
        $check(self::texts($data['description'] ?? null, 500), 'description must give an English text (en), other languages are optional.');

        $check(in_array($data['category'] ?? 'other', self::CATEGORIES, true), 'category must be one of '.implode(', ', self::CATEGORIES).'.');
        $check(! isset($data['homepage']) || $text('homepage', '~\Ahttps://[A-Za-z0-9.-]+(?:/[A-Za-z0-9._\~/%#-]*)?\z~'), 'homepage must be an https address.');
        $check(! isset($data['notes']) || self::texts($data['notes'], 4000), 'notes must give an English text (en) of at most 4000 characters.');
        $check(! isset($data['panel']) || (is_string($data['panel']) && VersionRange::isValid($data['panel'])), 'panel must be a version range like ">=1.1.0 <2.0.0".');
        $dependencies = $data['dependencies'] ?? [];
        $check(is_array($dependencies) && count($dependencies) <= 10 && array_all($dependencies, fn (mixed $range, int|string $id): bool => is_string($range) && VersionRange::isValid($range)
            && preg_match('/\A[a-z][a-z0-9-]{1,62}\z/', (string) $id) === 1 && $id !== ($data['id'] ?? null)), 'dependencies must map other extensions to version ranges.');

        $module = null;
        if (array_key_exists('module', $data)) {
            if (($data['api'] ?? null) !== '1.1') {
                throw new InvalidExtension(['A module needs extension API 1.1.']);
            }
            $module = ModuleManifest::parse(json_decode($json, false, 16)->module ?? null);
        }
        $devices = $module === null || array_key_exists('connection', $data) || array_key_exists('requests', $data);
        $connection = is_array($data['connection'] ?? null) ? $data['connection'] : [];
        $port = $connection['port'] ?? null;
        $check(! $devices || (array_diff(array_keys($connection), ['scheme', 'port', 'auth']) === [] && in_array($connection['scheme'] ?? null, ['https', 'http'], true)
            && is_int($port) && $port >= 1 && $port <= 65535 && in_array($connection['auth'] ?? null, self::AUTH, true)),
            'connection needs scheme (https or http), port and auth ('.implode(', ', self::AUTH).').');

        $requests = [];
        $rules = $data['requests'] ?? null;
        $check(! $devices || (is_array($rules) && array_is_list($rules) && $rules !== [] && count($rules) <= 50), 'requests must list 1 to 50 requests.');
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
            $data['category'] ?? 'other', $data['homepage'] ?? null, $data['notes'] ?? [], $data['panel'] ?? null, $dependencies,
            $connection['scheme'] ?? null, $port, $connection['auth'] ?? null, $requests, $settings, $interval, $timeout, $module);
    }

    /** Whether this panel speaks the extension's API: the same major version, not a newer minor one. */
    public function isSupported(): bool
    {
        [$major, $minor] = array_map(intval(...), explode('.', $this->api));
        [$ours, $newest] = array_map(intval(...), explode('.', self::API));

        return $major === $ours && $minor <= $newest;
    }

    /** Whether it was made for this version of the panel. A beta of 1.2.0 counts as 1.2.0. */
    public function fitsPanel(string $version): bool
    {
        return self::fits($this->panel, $version);
    }

    /** Whether a panel version is in a range; null: any. */
    public static function fits(?string $range, string $version): bool
    {
        return $range === null || self::within($version, $range);
    }

    /**
     * The extensions it needs that are missing or have another version.
     *
     * @param  array<string, string>  $installed  versions by extension
     * @return array<string, string> version ranges by extension
     */
    public function missing(array $installed): array
    {
        return array_filter($this->dependencies, fn (string $range, string $id): bool => ! isset($installed[$id]) || ! self::within($installed[$id], $range), ARRAY_FILTER_USE_BOTH);
    }

    private static function within(string $version, string $range): bool
    {
        return VersionRange::parse($range)?->contains((string) preg_replace('/-.*\z/', '', $version)) ?? false;
    }

    public function allows(string $method, string $target): bool
    {
        return array_any($this->requests, fn (AllowedRequest $request): bool => $request->allows($method, $target));
    }

    /** @phpstan-assert-if-true array<string, string> $texts */
    public static function texts(mixed $texts, int $length): bool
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

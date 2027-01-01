<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use stdClass;

/**
 * @phpstan-type Page array{key: string, path: string, title: array<string, string>, entry: string, style: string|null, nav: bool, placement: string|null}
 * @phpstan-type Route array{name: string, method: string, path: string, manage: bool, billing: bool, input: array<string,string>|null, requires: list<string>}
 */
final readonly class ModuleManifest
{
    private const array PERMISSIONS = ['servers.view', 'nodes.view', 'clusters.view', 'locations.view'];

    /**
     * @param  list<string>  $permissions
     * @param  list<Route>  $routes
     * @param  list<Page>  $pages
     * @param  array<string,string>  $feeds
     * @param  list<string>  $events
     * @param  list<string>  $notices
     */
    private function __construct(public array $permissions, public array $routes, public array $pages, public ?string $widget, public ?string $schedule, public array $feeds, public ?string $onConfigure, public array $events, public array $notices) {}

    /** @return list<string> */
    public function capabilities(): array
    {
        return [...array_map(fn (array $route): string => 'Billing GET '.$route['name'], array_values(array_filter($this->routes, fn (array $route): bool => $route['billing']))), ...array_map(fn (string $url): string => 'GET '.$url, array_values($this->feeds)),
            ...($this->onConfigure === null ? [] : ['Configure POST '.$this->onConfigure]),
            ...($this->schedule === null ? [] : ['Hourly POST '.$this->schedule]),
            ...($this->widget === null ? [] : ['Dashboard widget '.$this->widget]), ...array_map(fn (string $event): string => 'Read event '.$event, $this->events), ...array_map(fn (string $notice): string => 'Emit notice '.$notice, $this->notices)];
    }

    public static function parse(mixed $module): self
    {
        if (! $module instanceof stdClass || array_diff(array_keys((array) $module), ['permissions', 'routes', 'pages', 'widget', 'schedule', 'feeds', 'onConfigure', 'events', 'notices']) !== []
            || ! is_array($module->permissions ?? null) || count($module->permissions) > count(self::PERMISSIONS)
            || ! array_all($module->permissions, fn (mixed $p): bool => in_array($p, self::PERMISSIONS, true))
            || array_unique($module->permissions) !== $module->permissions
            || ! is_array($module->routes ?? null) || count($module->routes) > 50
            || ! is_array($module->pages ?? null) || count($module->pages) < 1 || count($module->pages) > 20) {
            throw new InvalidExtension(['Check the module permissions, routes and pages.']);
        }

        $routes = $pages = [];
        foreach ($module->routes as $route) {
            if (! $route instanceof stdClass || array_diff(array_keys((array) $route), ['name', 'method', 'path', 'manage', 'billing', 'input', 'requires']) !== []
                || ! is_string($route->name ?? null) || ! preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $route->name)
                || in_array($route->name, array_column($routes, 'name'), true)
                || ! in_array($route->method ?? null, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)
                || (property_exists($route, 'billing') && ! is_bool($route->billing))
                || (($route->billing ?? false) && ($route->method !== 'GET' || ($route->manage ?? false) || ! in_array('servers.view', $module->permissions, true) || ! is_string($route->path ?? null) || ! str_ends_with($route->path, '/{id}') || substr_count($route->path, '{') !== 1))
                || (property_exists($route, 'manage') && ! is_bool($route->manage))
                || ($route->method !== 'GET' && ! ($route->manage ?? false))
                || ! self::path($route->path ?? null, true)) {
                throw new InvalidExtension(['The module has an invalid or repeated route. Every method except GET requires manage.']);
            }
            $requires = $route->requires ?? [];
            if (! is_array($requires) || ! array_is_list($requires) || ! array_all($requires, fn (mixed $permission): bool => in_array($permission, $module->permissions, true)) || array_unique($requires) !== $requires || (($route->billing ?? false) && $requires !== [])) {
                throw new InvalidExtension(['Invalid module route permissions.']);
            }
            $input = property_exists($route, 'input') ? self::input($route->input, $route->method) : null;
            foreach ($routes as $other) {
                if ($other['method'] === $route->method && self::overlap($other['path'], $route->path)) {
                    throw new InvalidExtension(['Two module routes match the same request.']);
                }
            }
            $routes[] = ['name' => $route->name, 'method' => $route->method, 'path' => $route->path, 'manage' => $route->manage ?? false, 'billing' => $route->billing ?? false, 'input' => $input, 'requires' => $requires];
        }
        foreach ($module->pages as $page) {
            $title = (array) ($page->title ?? null);
            if (! $page instanceof stdClass || array_diff(array_keys((array) $page), ['key', 'path', 'title', 'entry', 'style', 'nav', 'placement']) !== []
                || ! is_string($page->key ?? null) || ! preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $page->key)
                || ! self::path($page->path ?? null, false) || in_array($page->path, array_column($pages, 'path'), true)
                || in_array($page->key, array_column($pages, 'key'), true)
                || ! ExtensionManifest::texts($title, 100) || preg_match('/[\x00-\x1f\x7f<>]/', implode('', $title))
                || ! ExtensionPackages::ui($page->entry ?? null, 'js')
                || (property_exists($page, 'style') && ! ExtensionPackages::ui($page->style, 'css'))
                || (property_exists($page, 'placement') && ! in_array($page->placement, ['server', 'node', 'settings'], true))
                || (($page->placement ?? null) === 'server' && ! in_array('servers.view', $module->permissions, true))
                || (($page->placement ?? null) === 'node' && ! in_array('nodes.view', $module->permissions, true))
                || (property_exists($page, 'nav') && ! is_bool($page->nav))) {
                throw new InvalidExtension(['Check each module page, its title and its files. Page keys and paths must be unique.']);
            }
            $pages[] = ['key' => $page->key, 'path' => $page->path, 'title' => $title, 'entry' => $page->entry, 'style' => $page->style ?? null, 'nav' => $page->nav ?? false, 'placement' => $page->placement ?? null];
        }

        $hook = $module->onConfigure ?? null;
        if ($hook !== null && ! array_any($routes, fn (array $route): bool => $route['name'] === $hook && $route['method'] === 'POST' && ! str_contains($route['path'], '{') && $route['requires'] === [])) {
            throw new InvalidExtension(['Check the widget key, hourly POST route and HTTPS feeds.']);
        }
        $widget = $module->widget ?? null;
        $schedule = $module->schedule ?? null;
        $feeds = $module->feeds ?? new stdClass;
        $scheduled = array_filter($routes, fn (array $r): bool => $r['name'] === $schedule && $r['method'] === 'POST' && ! str_contains($r['path'], '{') && $r['requires'] === []);
        if (($widget !== null && (! is_string($widget) || ! preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $widget)))
            || ($schedule !== null && $scheduled === []) || ! $feeds instanceof stdClass || count((array) $feeds) > 5) {
            throw new InvalidExtension(['Check the widget key, hourly POST route and HTTPS feeds.']);
        }
        $urls = [];
        foreach ((array) $feeds as $name => $url) {
            if (! is_string($name) || ! preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/', $name) || ! is_string($url) || ! ModuleFeed::valid($url)) {
                throw new InvalidExtension(['Check the widget key, hourly POST route and HTTPS feeds.']);
            }
            $urls[$name] = $url;
        }

        $events = $module->events ?? [];
        $notices = $module->notices ?? [];
        if (! is_array($events) || ! array_is_list($events) || ! array_all($events, fn (mixed $event): bool => $event === 'task.finished') || count($events) > 1
            || ($events !== [] && ! in_array('servers.view', $module->permissions, true))
            || ! is_array($notices) || ! array_is_list($notices) || ! array_all($notices, fn (mixed $notice): bool => in_array($notice, ['attention', 'recovered'], true)) || count($notices) !== count(array_unique($notices))) {
            throw new InvalidExtension(['Invalid module event or notice capability.']);
        }

        return new self(array_values($module->permissions), $routes, $pages, $widget, $schedule, $urls, $hook, $events, $notices);
    }

    /** @return array<string,string> */
    private static function input(mixed $input, string $method): array
    {
        if ($method === 'GET' || ! $input instanceof stdClass || count((array) $input) > 32) {
            throw new InvalidExtension(['Invalid module input schema.']);
        }

        foreach ((array) $input as $key => $type) {
            if (! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', (string) $key) || ! in_array($type, ['string', 'integer', 'number', 'boolean'], true)) {
                throw new InvalidExtension(['Invalid module input field.']);
            }
        }

        return (array) $input;
    }

    /** @return list<string> */
    public function requiredPermissions(string $name): array
    {
        $route = array_find($this->routes, fn (array $route): bool => $route['name'] === $name);

        return $route['requires'] ?? [];
    }

    public function accepts(string $name, mixed $body): bool
    {
        $route = array_find($this->routes, fn (array $route): bool => $route['name'] === $name);
        $schema = $route['input'] ?? null;
        if ($schema === null) {
            return true;
        }
        if (! is_array($body) || array_diff_key($body, $schema) !== [] || array_diff_key($schema, $body) !== []) {
            return false;
        }

        foreach ($schema as $key => $type) {
            $value = $body[$key];
            if (! match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                default => false,
            }) {
                return false;
            }
        }

        return true;
    }

    private static function path(mixed $path, bool $route): bool
    {
        if (! is_string($path) || strlen($path) > 512 || ! str_starts_with($path, '/')) {
            return false;
        }
        if ($path === '/') {
            return ! $route;
        }
        $names = [];
        foreach (explode('/', substr($path, 1)) as $part) {
            if (preg_match('/\A[a-z0-9-]{1,64}\z/', $part)) {
                continue;
            }
            if (! $route || ! preg_match('/\A\{([a-z][a-z0-9_]{0,39})\}\z/', $part) || isset($names[$part])) {
                return false;
            }
            $names[$part] = true;
        }

        return $route || ! str_starts_with($path.'/', '/-/');
    }

    private static function overlap(string $one, string $two): bool
    {
        $left = explode('/', $one);
        $right = explode('/', $two);
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $i => $part) {
            if ($part !== $right[$i] && ! str_starts_with($part, '{') && ! str_starts_with($right[$i], '{')) {
                return false;
            }
        }

        return true;
    }

    /** @return array{name: string, manage: bool, params: array<string, string>}|null */
    public function match(string $method, string $path): ?array
    {
        if (strlen($path) > 2048 || ! preg_match('~\A(?:/[A-Za-z0-9_-]{1,64})+\z~', $path)) {
            return null;
        }
        $values = explode('/', $path);
        foreach ($this->routes as $route) {
            $parts = explode('/', $route['path']);
            if ($route['method'] !== $method || count($parts) !== count($values)) {
                continue;
            }
            $params = [];
            foreach ($parts as $i => $part) {
                if (str_starts_with($part, '{')) {
                    $params[substr($part, 1, -1)] = $values[$i];
                } elseif ($part !== $values[$i]) {
                    continue 2;
                }
            }

            return ['name' => $route['name'], 'manage' => $route['manage'] || $method !== 'GET', 'params' => $params];
        }

        return null;
    }
}

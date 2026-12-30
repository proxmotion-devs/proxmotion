<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Enums\StorageHealth;

/**
 * What a reading found, checked: an extension's answer is input like any other
 * (docs/adr/0109 §4).
 *
 * @phpstan-type Metric array{key: string, label: string, value: float, unit: string, component: string|null}
 * @phpstan-type Event array{time: int|null, severity: string, message: string}
 * @phpstan-type Component array{kind: string, id: string, label: string, health: string, details: array<string, string|int|float|bool>, problem: string|null}
 */
final readonly class Observation
{
    public const array UNITS = ['celsius', 'percent', 'rpm', 'watt', 'kwh', 'volt', 'ampere', 'bytes', 'bytes_per_second', 'seconds', 'count'];

    public const array KINDS = ['cpu', 'memory', 'temperature', 'fan', 'psu', 'disk', 'raid', 'volume', 'network', 'battery', 'system', 'other'];

    private const int MAX_ITEMS = 500;

    private const int MAX_STATE = 65536;

    /** The newest entries of the device's own event log. */
    private const int MAX_EVENTS = 50;

    /**
     * @param  array<string, string>  $device
     * @param  list<Metric>  $metrics
     * @param  list<Component>  $components
     * @param  array<string, mixed>  $state
     * @param  list<Event>|null  $events  null: the extension does not read them
     */
    private function __construct(public array $device, public array $metrics, public array $components, public array $state, public ?array $events = null) {}

    /**
     * @param  array<mixed>  $data
     *
     * @throws ExtensionFailure
     */
    public static function check(array $data): self
    {
        $device = [];
        foreach (['vendor', 'model', 'serial', 'firmware', 'name'] as $key) {
            $value = self::text($data['device'][$key] ?? null, 120);
            if ($value !== null) {
                $device[$key] = $value;
            }
        }

        $components = [];
        foreach (self::items($data, 'components') as $item) {
            $id = self::text($item['id'] ?? null, 80);
            $label = self::text($item['label'] ?? null, 120);
            $details = is_array($item['details'] ?? null) ? $item['details'] : [];
            if ($id === null || $label === null || isset($components[$id]) || ! in_array($item['kind'] ?? null, self::KINDS, true)
                || StorageHealth::tryFrom(is_string($item['health'] ?? null) ? $item['health'] : '') === null || count($details) > 30) {
                throw self::wrong('component', $id ?? $label);
            }
            $kept = [];
            foreach ($details as $name => $value) {
                $name = self::text((string) $name, 80);
                $value = is_string($value) ? self::text($value, 200) : $value;
                if ($name !== null && (is_string($value) || is_int($value) || is_bool($value) || (is_float($value) && is_finite($value)))) {
                    $kept[$name] = $value;
                }
            }
            $components[$id] = ['kind' => $item['kind'], 'id' => $id, 'label' => $label, 'health' => $item['health'], 'details' => $kept, 'problem' => self::text($item['problem'] ?? null, 300)];
        }

        $metrics = [];
        foreach (self::items($data, 'metrics') as $item) {
            $key = $item['key'] ?? null;
            $label = self::text($item['label'] ?? null, 120);
            $value = $item['value'] ?? null;
            $component = $item['component'] ?? null;
            if (! is_string($key) || preg_match('/\A[a-z0-9][a-z0-9_.-]{0,79}\z/', $key) !== 1 || str_starts_with($key, 'panel.') || isset($metrics[$key]) || $label === null
                || ! (is_int($value) || is_float($value)) || ! is_finite((float) $value) || abs($value) > 1e18
                || ! in_array($item['unit'] ?? null, self::UNITS, true) || ($component !== null && ! (is_string($component) && isset($components[$component])))) {
                throw self::wrong('metric', is_string($key) ? $key : $label);
            }
            $metrics[$key] = ['key' => $key, 'label' => $label, 'value' => (float) $value, 'unit' => $item['unit'], 'component' => $component];
        }

        $state = is_array($data['state'] ?? null) ? $data['state'] : [];
        if (strlen((string) json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE)) > self::MAX_STATE) {
            throw new ExtensionFailure(ExtensionFailure::CRASHED, 'The extension wants to remember more than 64 KB.');
        }

        $events = null;
        if (isset($data['events'])) {
            $events = [];
            foreach (array_slice(self::items($data, 'events'), 0, self::MAX_EVENTS) as $item) {
                $message = self::text($item['message'] ?? null, 300);
                $time = $item['time'] ?? null;
                if ($message === null || ! in_array($item['severity'] ?? null, ['info', 'warning', 'critical'], true) || ($time !== null && ! is_int($time))) {
                    throw self::wrong('event', $message);
                }
                // A device without a clock starts in 1970; one far ahead is just as wrong.
                $events[] = ['time' => $time !== null && $time > 946684800 && $time < 4102444800 ? $time : null, 'severity' => $item['severity'], 'message' => $message];
            }
        }

        return new self($device, array_values($metrics), array_values($components), $state, $events);
    }

    /** Only these fields may leave the device page. Preserve identifiers and private extension state. */
    public function forDisplay(DeviceConnection $connection): self
    {
        $components = $this->components;
        foreach ($components as $i => $part) {
            $components[$i]['label'] = $connection->publicText($part['label']);
            if ($part['problem'] !== null) {
                $components[$i]['problem'] = $connection->publicText($part['problem']);
            }
            $components[$i]['details'] = array_map(fn (mixed $value): mixed => is_string($value) ? $connection->publicText($value) : $value, $part['details']);
        }
        $metrics = $this->metrics;
        foreach ($metrics as $i => $metric) {
            $metrics[$i]['label'] = $connection->publicText($metric['label']);
        }

        $events = $this->events === null ? null : array_map(fn (array $event): array => [
            'time' => $event['time'], 'severity' => $event['severity'], 'message' => $connection->publicText($event['message']),
        ], $this->events);

        return new self(array_map($connection->publicText(...), $this->device), $metrics, $components, $this->state, $events);
    }

    /**
     * @param  array<mixed>  $data
     * @return list<array<mixed>>
     */
    private static function items(array $data, string $key): array
    {
        $items = $data[$key] ?? [];
        if (! is_array($items) || ! array_is_list($items) || count($items) > self::MAX_ITEMS || ! array_all($items, fn (mixed $item): bool => is_array($item))) {
            throw new ExtensionFailure(ExtensionFailure::CRASHED, 'The extension reported more than '.self::MAX_ITEMS." {$key} or something else than a list of them.");
        }

        return $items;
    }

    private static function wrong(string $kind, ?string $name): ExtensionFailure
    {
        return new ExtensionFailure(ExtensionFailure::CRASHED, "The extension reported a {$kind} the panel does not understand".($name === null ? '.' : ": {$name}."));
    }

    private static function text(mixed $value, int $length): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($value))), 0, $length);

        return $value === '' ? null : $value;
    }
}

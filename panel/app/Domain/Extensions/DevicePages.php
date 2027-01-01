<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Models\Extension;
use App\Models\ExtensionDevice;
use App\Models\ExtensionVersion;
use App\Models\Location;
use App\Models\Node;
use App\Models\User;
use App\Support\Locales;
use Closure;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * What the pages of an extension and of its devices show (docs/adr/0109 §9),
 * in the administrator's language where the extension brings a translation.
 * The password never leaves the server, the user name only for those who may change it.
 */
final readonly class DevicePages
{
    private const array LISTED = ['id', 'uuid', 'extension_id', 'node_id', 'location_id', 'name', 'host', 'port', 'is_enabled', 'status', 'error', 'health', 'read_at', 'attempted_at', 'next_read_at', 'claimed_until', 'responsible_id'];

    public function __construct(private Extensions $extensions, private ExtensionCenter $center) {}

    /** @return array<string, mixed> */
    public function extension(Extension $extension): array
    {
        $extension->loadCount('devices')->load(['currentVersion' => fn ($query) => $query->select(ExtensionVersion::LISTED), 'currentVersion.installer:id,name']);

        return [...$this->center->row($extension), 'previous' => $this->extensions->previous($extension)];
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function devices(Extension $extension): LengthAwarePaginator
    {
        $text = $this->translator($extension);

        return $extension->devices()->inScope()->select(self::LISTED)->with(['node:id,uuid,name,cluster_id', 'location:id,uuid,name', 'responsible:id,name'])
            ->orderBy('name')->orderBy('id')->paginate(25)->withQueryString()->through(fn (ExtensionDevice $device): array => self::row($device->setRelation('extension', $extension), $text));
    }

    /**
     * What the form of a device needs, or null when the extension cannot be read.
     *
     * @return array<string, mixed>|null
     */
    public function form(Extension $extension): ?array
    {
        $manifest = self::manifest($extension);
        if ($manifest === null) {
            return null;
        }
        $locale = app()->getLocale();

        return [
            'scheme' => $manifest->scheme, 'port' => $manifest->port, 'auth' => $manifest->auth,
            'settings' => array_map(fn (array $field): array => [...$field, 'label' => $field['label'][$locale] ?? $field['label']['en']], $manifest->settings),
            'nodes' => self::nodes(),
            'responsibles' => User::query()->whereNull('disabled_at')->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $user): array => ['value' => (string) $user->id, 'label' => $user->name])->all(),
            'locations' => Location::query()->inScope()->orderBy('name')->get(['uuid', 'name'])
                ->map(fn (Location $location): array => ['value' => $location->uuid, 'label' => $location->name])->all(),
        ];
    }

    /** @return array<int, array{value: string, label: string}> */
    public static function nodes(): array
    {
        return Node::query()->inScope()->with('cluster:id,name')->orderBy('name')->get(['id', 'uuid', 'name', 'cluster_id'])
            ->map(fn (Node $node): array => ['value' => $node->uuid, 'label' => "{$node->name} ({$node->cluster->name})"])->all();
    }

    /** @return array<string, mixed> */
    public function device(ExtensionDevice $device, bool $manage): array
    {
        $extension = $device->extension;
        $text = $this->translator($extension);
        $manifest = self::manifest($extension);
        $locale = app()->getLocale();
        $missing = $manifest === null || $device->status !== ExtensionDevice::BLOCKED ? [] : array_map(
            fn (string $key): string => array_column($manifest->settings, 'label', 'key')[$key][$locale] ?? array_column($manifest->settings, 'label', 'key')[$key]['en'],
            DeviceSettings::of($manifest, $device->settings)->missing);

        return [
            ...self::row($device, $text),
            ...($missing === [] ? [] : ['error' => __('The device needs these settings: :names. Edit it.', ['names' => implode(', ', $missing)])]),
            'username' => $manage ? (string) $device->username : '', 'has_password' => $device->password !== null, 'public_key' => $device->public_key,
            'settings' => $manifest === null ? $device->settings : DeviceSettings::of($manifest, $device->settings)->values,
            'about' => (object) ($device->device ?? []),
            'components' => array_map(fn (array $component): array => [
                'kind' => $component['kind'], 'id' => $component['id'], 'label' => $text($component['label']), 'native' => self::native($component['details']), 'health' => $component['health'],
                'problem' => $component['problem'] === null ? null : $text($component['problem']),
                'details' => array_map(fn (string $name, mixed $value): array => ['label' => $text($name), 'value' => is_string($value) ? $text($value) : $value],
                    array_keys($component['details']), array_values($component['details'])),
            ], $device->components ?? []),
            'metrics' => array_map(fn (array $metric): array => [...$metric, 'label' => $text($metric['label'])], $device->metrics ?? []),
            'limits' => self::limits($device, $text),
            'availability' => (new DeviceHistory)->availability($device),
            'events' => $device->events === null ? null : array_map(fn (array $event): array => [
                ...$event, 'time' => $event['time'] === null ? null : now()->setTimestamp($event['time'])->toIso8601String(),
            ], $device->events),
        ];
    }

    /**
     * What the device itself calls a part, as printed on it: the panel's own numbers only count.
     *
     * @param  array<string, mixed>  $details
     */
    private static function native(array $details): ?string
    {
        foreach (['Slot', 'Sensor', 'Name'] as $name) {
            if (is_string($details[$name] ?? null) && $details[$name] !== '') {
                return $details[$name];
            }
        }

        return null;
    }

    /**
     * @param  Closure(string): string  $text
     * @return list<array<string, mixed>>
     */
    private static function limits(ExtensionDevice $device, Closure $text): array
    {
        $figures = array_column($device->metrics ?? [], null, 'key');
        $limits = [];
        foreach ($device->limits ?? [] as $key => $limit) {
            $figure = $figures[$key] ?? null;
            $limits[] = [
                ...$limit, 'key' => (string) $key, 'label' => $text($figure['label'] ?? $limit['label']),
                'reported' => $figure !== null && $figure['unit'] === $limit['unit'], 'health' => $device->limit_problems[$key]['health'] ?? null,
            ];
        }

        return $limits;
    }

    /**
     * @param  Closure(string): string  $text
     * @return array<string, mixed>
     */
    private static function row(ExtensionDevice $device, Closure $text): array
    {
        return [
            'uuid' => $device->uuid, 'name' => $device->name, 'host' => $device->host, 'port' => $device->port,
            'node' => $device->node?->only(['uuid', 'name']), 'location' => $device->location?->only(['uuid', 'name']),
            'responsible' => $device->responsible === null ? null : ['id' => (string) $device->responsible->id, 'name' => $device->responsible->name],
            'is_enabled' => $device->is_enabled, 'status' => $device->status, 'error' => $device->error === null ? null : $text($device->error),
            'health' => $device->health->value, 'read_at' => $device->read_at?->toIso8601String(), 'attempted_at' => $device->attempted_at?->toIso8601String(),
            // Read right now, or within the next minute.
            'reading' => $device->is_enabled && $device->extension->current_version_id !== null && $device->extension->disabled_at === null && ($device->claimed_until?->isFuture() === true || $device->next_read_at?->isPast() === true),
        ];
    }

    public static function manifest(Extension $extension): ?ExtensionManifest
    {
        try {
            $manifest = $extension->currentVersion?->parsedManifest();

            return $manifest?->scheme === null ? null : $manifest;
        } catch (InvalidExtension) {
            return null;
        }
    }

    /**
     * Keep only the package translations used in summaries. A node or report
     * request never opens package files, even after an uninstall.
     *
     * @return array<string, array<string, string>>
     */
    public static function translations(string $directory, ExtensionVersion $version, Observation $found): array
    {
        $keys = array_fill_keys(array_filter([
            ...array_column($found->metrics, 'label'), ...array_column($found->components, 'label'),
            ...array_column($found->components, 'problem'),
        ], is_string(...)), true);
        $translations = [];
        foreach (array_intersect($version->languages, Locales::SUPPORTED) as $locale) {
            if ($locale !== 'en') {
                $translations[$locale] = array_intersect_key(self::texts($directory, $locale), $keys);
            }
        }

        return $translations;
    }

    /** @return array<string, string> */
    private static function texts(string $directory, string $locale): array
    {
        return json_decode((string) @file_get_contents("{$directory}/lang/{$locale}.json"), true) ?: [];
    }

    /** @return Closure(string): string */
    private function translator(Extension $extension): Closure
    {
        $texts = [];
        $version = $extension->currentVersion;
        $locale = app()->getLocale();
        // English is the text itself: no extension brings a file for it.
        if ($version !== null && $locale !== 'en' && in_array($locale, $version->languages, true)) {
            try {
                $texts = self::texts($this->extensions->files($version, $extension->key), $locale);
            } catch (InvalidExtension) {
                // Damaged files are named on the page; the texts stay English.
            }
        }

        return self::translate($texts);
    }

    /** @return Closure(string): string */
    public static function summaryText(ExtensionDevice $device): Closure
    {
        return self::translate($device->translations[app()->getLocale()] ?? []);
    }

    /**
     * @param  array<string, string>  $texts
     * @return Closure(string): string
     */
    private static function translate(array $texts): Closure
    {
        return fn (string $key): string => is_string($texts[$key] ?? null) ? $texts[$key] : (string) __($key);
    }
}

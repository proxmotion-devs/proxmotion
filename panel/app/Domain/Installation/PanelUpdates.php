<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use App\Domain\Notifications\AdminNotifier;
use App\Domain\Settings\PanelSettings;
use App\Enums\NotificationEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class PanelUpdates
{
    private const string FILE = 'panel-updates.json';

    public function __construct(private ReleaseCatalog $catalog, private AdminNotifier $notifier) {}

    /** @return array<string,mixed> */
    private function state(): array
    {
        $raw = Storage::disk('local')->get(self::FILE);
        $state = $raw === null ? [] : json_decode($raw, true);

        return is_array($state) ? $state : [];
    }

    /** @param array<string,mixed> $state */
    private function save(array $state): void
    {
        $path = Storage::disk('local')->path(self::FILE);
        File::ensureDirectoryExists(dirname($path));
        File::replace($path, json_encode($state, JSON_THROW_ON_ERROR), 0600);
    }

    public function channel(): ?string
    {
        $saved = config('proxmotion.update_channel');
        if ($saved !== null) {
            return is_string($saved) && isset(ReleaseCatalog::CHANNELS[$saved]) ? $saved : null;
        }

        return ReleaseCatalog::channel((string) config('proxmotion.version'));
    }

    /** @param array<string,mixed> $state */
    private function newer(array $state): ?string
    {
        $current = (string) config('proxmotion.version');
        $target = $state['catalog'][$this->channel()][0]['version'] ?? null;

        return is_string($target) && ReleaseCatalog::channel($current) !== null && version_compare($target, $current, '>') ? $target : null;
    }

    public function available(): ?string
    {
        $state = $this->state();

        return empty($state['failed']) ? $this->newer($state) : null;
    }

    /** @return array<string,mixed> */
    public function page(): array
    {
        $state = $this->state();
        $current = (string) config('proxmotion.version');
        $channels = [];
        foreach ($state['catalog'] ?? [] as $name => $entries) {
            $target = $entries[0]['version'] ?? null;
            $entries = array_map(static fn (array $entry): array => [...$entry, 'notes_html' => ReleaseNotes::render($entry['notes'])], $entries);
            $channels[$name] = ['entries' => $entries, 'available' => $target !== null && ReleaseCatalog::channel($current) !== null && version_compare($target, $current, '>'), 'newer' => $this->newerVersions((string) $name)];
        }

        return [
            'current' => $current, 'channel' => $this->channel(),
            'configured' => config('proxmotion.update_channel') !== null,
            'automatic' => (bool) PanelSettings::get('update_checks'),
            'compose' => self::inContainer(),
            'checked' => $state['checked'] ?? null, 'failed' => $state['failed'] ?? null,
            'channels' => $channels, 'history' => $state['history'] ?? [],
        ];
    }

    /**
     * Whether the panel runs in Docker, where the native host agent and its commands do not apply.
     */
    public static function inContainer(): bool
    {
        return config('proxmotion.compose_version') !== null || config('proxmotion.container') === true;
    }

    /**
     * The releases of a channel newer than the installed version, newest
     * first: the targets the Update Center offers (docs/adr/0069 §2).
     *
     * @return list<string>
     */
    public function newerVersions(string $channel): array
    {
        $current = (string) config('proxmotion.version');
        if (ReleaseCatalog::channel($current) === null) {
            return [];
        }

        $versions = [];
        foreach ($this->state()['catalog'][$channel] ?? [] as $entry) {
            $version = is_array($entry) ? ($entry['version'] ?? null) : null;
            if (is_string($version) && version_compare($version, $current, '>')) {
                $versions[] = $version;
            }
        }

        return $versions;
    }

    /**
     * Remember the version that runs now, so that the next upgrade knows which
     * version it comes from (docs/adr/0070 §1), also after an installation or
     * an upgrade without migrations. Never fails its caller.
     */
    public function recordInstalledVersion(): void
    {
        try {
            Cache::lock('panel:updates:check', 120)->block(5, fn () => $this->save($this->withInstalledVersion($this->state())));
        } catch (Throwable $error) {
            report($error);
        }
    }

    /**
     * @param  array<string,mixed>  $state
     * @return array<string,mixed>
     */
    private function withInstalledVersion(array $state): array
    {
        $version = (string) config('proxmotion.version');

        if (($state['history'][0]['version'] ?? null) !== $version) {
            $state['history'] = array_slice([['version' => $version, 'seen' => now()->toIso8601String()], ...($state['history'] ?? [])], 0, 30);
        }

        return $state;
    }

    public function check(): bool
    {
        return Cache::lock('panel:updates:check', 120)->get(function (): bool {
            $state = $this->state();
            $state = $this->withInstalledVersion($state);
            try {
                $state['catalog'] = $this->catalog->fetch();
            } catch (Throwable $error) {
                $state['failed'] = now()->toIso8601String();
                $this->save($state);
                report($error);

                return false;
            }
            $state['checked'] = now()->toIso8601String();
            unset($state['failed']);
            $target = $this->newer($state);
            $this->save($state);
            if ($target === null) {
                $this->notifier->recovered(NotificationEvent::PanelUpdate);
            }
            if ($target !== null && ! in_array($target, $state['announced'] ?? [], true) && PanelSettings::get('notifications_enabled')) {
                $this->notifier->panelUpdate($target);
                $state['announced'] = array_slice([$target, ...($state['announced'] ?? [])], 0, 30);
                $this->save($state);
            }

            return true;
        }) === true;
    }
}

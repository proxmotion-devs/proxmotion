<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use App\Domain\Errors\ErrorCode;
use App\Domain\Errors\ErrorEnd;
use App\Domain\Errors\ErrorEvent;
use App\Domain\Errors\ErrorRecorder;
use App\Domain\Notifications\AdminNotifier;
use App\Domain\Settings\PanelSettings;
use App\Enums\NotificationEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** One atomic snapshot on the same private volume as PanelUpdates. */
final class ComponentChecks
{
    private const FILE = 'component-checks.json';

    public function __construct(private Components $components, private PanelUpdates $updates, private ErrorRecorder $errors) {}

    /** @return array<string,mixed> */
    private function state(): array
    {
        // Read on every admin page for the alerts: a damaged file means not checked yet.
        $state = json_decode((string) Storage::disk('local')->get(self::FILE), true, 32);

        return is_array($state) ? $state : [];
    }

    /** @param array<string,mixed> $state */
    private function save(array $state): void
    {
        $path = Storage::disk('local')->path(self::FILE);
        File::ensureDirectoryExists(dirname($path));
        File::replace($path, json_encode($state, JSON_THROW_ON_ERROR), 0600);
    }

    public function check(): bool
    {
        if (! PanelSettings::get('component_checks')) {
            $this->errors->recover('upgrade', 'components', by: ErrorEnd::Gone);

            return true;
        }

        return Cache::lock('panel:components:check', 90)->get(function (): bool {
            $state = $this->state();
            $packages = null;
            try {
                $packages = $this->components->installed();
                $targets = $this->updates->newerVersions($this->updates->channel() ?? '');
                $findings = app(Osv::class)->check($packages, $targets);
            } catch (Throwable) {
                // Transport errors can contain URLs and response bodies. Never report them.
                $state['unknown'] = $packages === null;
                $state['failures'] = ($state['failures'] ?? 0) + 1;
                $this->save($state);
                if ($state['failures'] >= 2) {
                    $this->errors->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::ComponentCheckFailed, 'upgrade', 'components', condition: true));
                }

                return false;
            }

            $announced = $state['announced'] ?? [];
            $mail = [];
            if (PanelSettings::get('notifications_enabled')) {
                foreach ($findings as $finding) {
                    if (! array_intersect($announced, $finding['ids'])) {
                        $mail[] = $finding;
                    }
                    $announced = array_unique([...$announced, ...$finding['ids']]);
                }
            }
            $this->save([
                'checked' => now()->toIso8601String(), 'version' => config('proxmotion.version'),
                'findings' => $findings, 'announced' => array_values($announced),
                'remediated' => Remediated::after($state, $findings),
            ]);
            $this->errors->recover('upgrade', 'components');
            if ($mail !== []) {
                app(AdminNotifier::class)->componentVulnerabilities($mail);
            }

            if ($this->serious() === []) {
                app(AdminNotifier::class)->recovered(NotificationEvent::ComponentVulnerability, 'packages');
            }

            return true;
        }) === true;
    }

    /** @return array<int,array<string,mixed>> */
    public function serious(): array
    {
        $state = $this->state();
        if (($state['version'] ?? null) !== config('proxmotion.version')) {
            return [];
        }

        return array_filter($state['findings'] ?? [], fn (array $row): bool => in_array($row['severity'], ['critical', 'high'], true));
    }

    /** @return array<string,mixed> */
    public function page(): array
    {
        $state = $this->state();
        $current = isset($state['version']) && $state['version'] === config('proxmotion.version');
        $findings = $current ? $state['findings'] : [];
        $targets = $this->updates->newerVersions($this->updates->channel() ?? '');
        foreach ($findings as $i => $row) {
            $findings[$i]['cve'] = HostAdvisories::cve($row['ids']);
            unset($findings[$i]['ids'], $findings[$i]['fixes']);
            if (! in_array($row['fixed'], $targets, true)) {
                $findings[$i]['fixed'] = null;
            }
        }

        return [
            'enabled' => (bool) PanelSettings::get('component_checks'),
            'checked' => $current ? $state['checked'] : null,
            'unknown' => $state['unknown'] ?? false, 'failed' => ! empty($state['failures']),
            'findings' => $findings,
            'remediated' => Remediated::page($state),
        ];
    }
}

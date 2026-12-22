<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\SystemHealth;

/**
 * Turns what System health observes into errors that last until the check
 * passes again (docs/adr/0073 §1): missing settings, services that do not
 * run on the host, missing heartbeats, full disks.
 */
final readonly class HealthErrors
{
    /** Failed jobs are recorded one by one, when they fail. */
    private const array SKIPPED = ['failed_jobs'];

    /** What pages and jobs record when the service of a check is away. */
    private const array OUTAGES = ['database' => ErrorCode::DatabaseFailed, 'redis' => ErrorCode::RedisUnavailable];

    public function __construct(private SystemHealth $health, private ErrorRecorder $errors) {}

    public function collect(): void
    {
        foreach ($this->health->checks() as $check) {
            if (in_array($check->key, self::SKIPPED, true)) {
                continue;
            }

            // Its heartbeat waits in the queue behind the job it is working on.
            if ($check->key === 'worker' && $check->status !== 'ok' && WorkerActivity::busy()) {
                continue;
            }

            if (in_array($check->status, ['critical', 'warning'], true)) {
                $this->errors->capture(fn (): ErrorEvent => self::event($check));
            } elseif ($check->status === 'ok') {
                $this->errors->recover('health', $check->key);

                if (($outage = self::OUTAGES[$check->key] ?? null) !== null) {
                    $this->errors->recoverOutage($outage);
                }
            }
        }

        $this->errors->recoverQuiet();
    }

    private static function event(HealthCheck $check): ErrorEvent
    {
        [$code, $parameters] = match (true) {
            $check->key === 'console' && str_contains($check->message, 'ALLOWED_ORIGINS') => [ErrorCode::ConsoleOriginsMissing, []],
            in_array($check->key, ['worker', 'scheduler'], true) => [ErrorCode::HeartbeatMissed, ['component' => $check->key]],
            $check->key !== 'host_agent' && str_starts_with($check->key, 'host_') => [ErrorCode::HostServiceFailed, [
                'unit' => (string) ($check->parameters['unit'] ?? substr($check->key, 5)),
                'state' => (string) ($check->parameters['state'] ?? 'unknown'),
            ]],
            $check->key === 'database' => [ErrorCode::DatabaseFailed, []],
            $check->key === 'redis' => [ErrorCode::RedisUnavailable, []],
            default => [ErrorCode::PanelHealthFailed, ['check' => str_replace('_', ' ', $check->key)]],
        };
        $replace = [];

        foreach ($check->parameters as $name => $value) {
            $replace[':'.$name] = (string) $value;
        }

        return ErrorEvent::make($code, 'health', $check->key, message: strtr($check->message, $replace), parameters: $parameters, condition: true);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\SystemHealth;
use App\Models\ErrorGroup;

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

    /** Checks of one service seen from two sides: the first records nothing while the second fails. */
    private const array SAME = [
        'worker' => 'host_proxmotion-worker',
        'scheduler' => 'host_proxmotion-scheduler',
        'host_redis-server' => 'redis',
        'host_mariadb' => 'database',
    ];

    public function __construct(private SystemHealth $health, private ErrorRecorder $errors) {}

    public function collect(): void
    {
        $checks = $this->health->checks();

        foreach ($checks as $check) {
            $this->settle($check, self::failing($checks));
        }

        $this->errors->recoverQuiet();
    }

    /**
     * Look now, because an administrator asked: a service that answers has
     * ended its outage without the quiet minutes a scheduled look waits for.
     *
     * @return string|null what the check of this error said; null when it said nothing about it
     */
    public function check(ErrorGroup $group): ?string
    {
        $key = self::checks($group);
        $status = null;

        $checks = $this->health->checks();

        foreach ($checks as $check) {
            $said = $this->settle($check, self::failing($checks), asked: $check->key === $key);
            $status = $check->key === $key ? $said : $status;
        }

        return $status;
    }

    /**
     * The check on System health that tells whether this error is over.
     */
    public static function checks(ErrorGroup $group): ?string
    {
        if ($group->source === 'health') {
            return $group->operation;
        }

        if ($group->source !== 'panel' || ($group->code === ErrorCode::DatabaseFailed->value && ! in_array($group->summary, ErrorRecorder::DATABASE_OUTAGES, true))) {
            return null;
        }

        $key = array_search(ErrorCode::tryFrom($group->code), self::OUTAGES, true);

        return $key === false ? null : $key;
    }

    /**
     * @param  list<HealthCheck>  $checks
     * @return list<string>
     */
    private static function failing(array $checks): array
    {
        return array_column(array_filter($checks, fn (HealthCheck $check): bool => $check->status === 'critical'), 'key');
    }

    /**
     * @param  list<string>  $failing  the keys of the checks that fail now
     * @return string|null the status it was recorded with; null when it was left alone
     */
    private function settle(HealthCheck $check, array $failing, bool $asked = false): ?string
    {
        if (in_array($check->key, self::SKIPPED, true)) {
            return null;
        }

        // Its heartbeat waits in the queue behind the job it is working on.
        if ($check->key === 'worker' && $check->status !== 'ok' && WorkerActivity::busy()) {
            return null;
        }

        if ($check->status === 'critical' && in_array(self::SAME[$check->key] ?? null, $failing, true)) {
            return $check->status;
        }

        if (in_array($check->status, ['critical', 'warning'], true)) {
            $this->errors->capture(fn (): ErrorEvent => self::event($check));
        } elseif ($check->status === 'disabled') {
            // Switched off on purpose: there is nothing left to fail.
            $this->errors->recover('health', $check->key, by: ErrorEnd::Gone);
        } elseif ($check->status === 'ok') {
            $this->errors->recover('health', $check->key, by: ErrorEnd::Check);

            if (($outage = self::OUTAGES[$check->key] ?? null) !== null) {
                $this->errors->recoverOutage($outage, $asked);
            }
        }

        return $check->status;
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

        return ErrorEvent::make($code, 'health', $check->key, message: $check->message, parameters: $parameters, condition: true, phrase: $check->parameters);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Health;

use App\Domain\Errors\ErrorSanitizer;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Laravel's table of jobs that ended with an exception, grouped by job and
 * cause. The panel never runs them again: what they worked on (a task, a
 * delivery, a backup) says itself how it ended and offers its own retry.
 */
final class FailedJobs
{
    /** The latest failures looked at. */
    public const int LIMIT = 200;

    private const int CHUNK = 200;

    public static function table(): ?Builder
    {
        return in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true)
            ? DB::connection(config('queue.failed.database'))->table(config()->string('queue.failed.table'))
            : null;
    }

    /**
     * @return list<array{key: string, job: string, exception: string, cause: string, count: int, first_at: string, last_at: string, until: int}>
     */
    public static function groups(): array
    {
        $groups = [];

        foreach (self::table()?->latest('id')->limit(self::LIMIT)->get(['id', 'payload', 'exception', 'failed_at'])->all() ?? [] as $row) {
            $about = self::describe($row);
            $at = Carbon::parse((string) $row->failed_at)->toIso8601String();
            $groups[$about['key']] ??= [...$about, 'count' => 0, 'first_at' => $at, 'last_at' => $at, 'until' => (int) $row->id];
            $groups[$about['key']]['count']++;
            $groups[$about['key']]['first_at'] = $at;
        }

        return array_values($groups);
    }

    /**
     * Remove the failures of one group up to the latest one the administrator saw.
     */
    public static function forget(string $key, int $until, User $actor, ?string $ip): int
    {
        $ids = [];
        $about = null;

        self::table()?->where('id', '<=', $until)->select(['id', 'payload', 'exception'])->chunkById(self::CHUNK, function ($rows) use ($key, &$ids, &$about): void {
            foreach ($rows as $row) {
                $found = self::describe($row);

                if ($found['key'] === $key) {
                    $ids[] = (int) $row->id;
                    $about = $found;
                }
            }
        });

        $removed = 0;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $removed += (int) self::table()?->whereIn('id', $chunk)->delete();
        }

        if ($removed > 0 && $about !== null) {
            AuditLog::record('failed_jobs.removed', $actor, null, ['job' => $about['job'], 'cause' => $about['cause'], 'count' => $removed], $ip);
        }

        return $removed;
    }

    /**
     * The name of a job's class, never anything else of its payload.
     */
    public static function name(object $row): string
    {
        $payload = json_decode((string) ($row->payload ?? ''), true);
        $name = is_array($payload) ? ($payload['displayName'] ?? null) : null;

        return is_string($name) && preg_match('/^[\w\\\\]+$/', $name) === 1 ? class_basename($name) : '—';
    }

    /**
     * @return array{key: string, job: string, exception: string, cause: string}
     */
    private static function describe(object $row): array
    {
        // "Class: message in /path/File.php:12", then the trace, which may hold arguments.
        $text = preg_split('/\nStack trace:\n/', (string) ($row->exception ?? ''), 2)[0] ?? '';
        $matched = preg_match('/^([\w\\\\]+)(?:: (.*))? in \S+:\d+$/s', $text, $parts) === 1;
        $exception = $matched ? class_basename($parts[1]) : '—';
        $message = $matched ? ($parts[2] ?? '') : '';

        // The message of a database error holds the statement with its values.
        if (preg_match('/SQLSTATE\[(\w+)\]/', $message, $state) === 1) {
            $message = 'SQLSTATE '.$state[1];
        }

        $cause = strtok(ErrorSanitizer::text($message, 500), "\n") ?: '';
        $job = self::name($row);

        return ['key' => hash('sha256', $job.'|'.$exception.'|'.ErrorSanitizer::normalize($cause)), 'job' => $job, 'exception' => $exception, 'cause' => $cause];
    }
}

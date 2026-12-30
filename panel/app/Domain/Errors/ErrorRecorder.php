<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use App\Domain\Notifications\AdminNotifier;
use App\Models\ApiToken;
use App\Models\ErrorEpisode;
use App\Models\ErrorGroup;
use App\Models\ErrorOccurrence;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Throwable;
use WeakMap;

/**
 * Records failures for the error center (docs/adr/0073). Every adapter goes
 * through here. Nothing it does may change the operation that failed, so
 * capture(), report() and recover() never throw: what the database does not
 * take waits in ErrorSpool.
 */
final class ErrorRecorder
{
    /** New kinds of errors recorded per hour; the rest are only counted. */
    private const int NEW_GROUPS_PER_HOUR = 200;

    private const int SAMPLES_PER_DAY = 20;

    /** Earlier episodes kept of one error. */
    private const int EPISODES = 20;

    /** Errors noticed where nothing reports a later success: they end when they stop coming back. */
    public const array WITHOUT_SUCCESS = ['panel', 'web', 'queue', 'browser'];

    /** Clearly longer than a day, or what fails once a day would end and come back every day. */
    private const int QUIET_HOURS = 36;

    /** An outage has ended only once its service has worked for a while. */
    private const int OUTAGE_QUIET_MINUTES = 10;

    /** What a query fails with when the database cannot be reached, not when the query is wrong. */
    public const array DATABASE_OUTAGES = ['SQLSTATE 1040', 'SQLSTATE 1045', 'SQLSTATE 2002', 'SQLSTATE 2006', 'SQLSTATE 08004', 'SQLSTATE 08006', 'SQLSTATE 08S01'];

    /** @var WeakMap<Throwable, true> exceptions an adapter has recorded already */
    private WeakMap $claimed;

    /** Set while recording: a failure of the recorder itself is never recorded. */
    private bool $busy = false;

    public function __construct(private readonly ErrorSpool $spool)
    {
        $this->claimed = new WeakMap;
    }

    /**
     * @param  Closure(): (ErrorEvent|null)  $event  built inside the guard; null to record nothing
     * @param  Throwable|null  $cause  the exception behind it, so report() does not count it again
     */
    public function capture(Closure $event, ?Throwable $cause = null): void
    {
        if ($cause !== null) {
            $this->claim($cause);
        }

        if ($this->busy) {
            return;
        }

        $this->busy = true;
        $built = null;

        try {
            $built = $event();

            if ($built === null) {
                return;
            }

            $this->store($built);
        } catch (Throwable $e) {
            // Without what the adapter could not read, the exception still says what failed.
            $built ??= $cause === null ? null : $this->fallback($cause);

            if ($built !== null) {
                $this->spool->append($built);
            }

            $this->diagnose($e);
        } finally {
            $this->busy = false;
        }

        if ($built !== null && ErrorContext::command() !== null) {
            $this->markCommand(ErrorContext::command());
        }
    }

    /**
     * The exception belongs to an error an adapter records with more context.
     */
    public function claim(Throwable $e): void
    {
        $this->claimed[$e] = true;
    }

    public function isClaimed(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (isset($this->claimed[$cause])) {
                return true;
            }
        }

        return false;
    }

    /**
     * An exception the application reported (bootstrap/app.php) that no
     * adapter recorded: with its own code when it is known, otherwise as a
     * failure of the job, request or command it happened in.
     */
    public function report(Throwable $e): void
    {
        if ($this->isClaimed($e) || $e instanceof ExceptionInterface) {
            return;
        }

        $this->capture(fn (): ErrorEvent => self::describe($e), $e);
    }

    private static function describe(Throwable $e): ErrorEvent
    {
        $message = ExceptionCodes::message($e);
        $code = ExceptionCodes::for($e);

        if ($code !== null) {
            // One outage fails many pages and jobs: one error, whichever noticed it.
            return ErrorEvent::make($code, 'panel', message: $message, parameters: ['exception' => ExceptionCodes::origin($e)], discriminator: ErrorSanitizer::normalize(ErrorSanitizer::text($message, 1000)));
        }

        $origin = ExceptionCodes::origin($e);
        $class = $e::class;

        if (($job = ErrorContext::job()) !== null) {
            return ErrorEvent::make(ErrorCode::QueueJobFailed, 'queue', class_basename($job), message: $message, parameters: ['job' => class_basename($job), 'exception' => $origin], discriminator: $class);
        }

        if (app()->bound('request') && ($route = request()->route()) !== null) {
            $name = $route->getName() ?? $route->uri();
            $token = request()->attributes->get('api_token');

            return ErrorEvent::make(ErrorCode::WebRequestFailed, 'web', $name, message: $message, parameters: ['route' => $name, 'exception' => $origin], discriminator: $class,
                billingSystem: $token instanceof ApiToken ? $token->billing_system_id : null);
        }

        if (($command = ErrorContext::command()) !== null) {
            return ErrorEvent::make(ErrorCode::ScheduledCommandFailed, 'command', $command, message: $message, parameters: ['command' => $command, 'exception' => $origin], discriminator: $class);
        }

        return ErrorEvent::make(ErrorCode::Unknown, 'panel', message: $message, parameters: ['exception' => $origin], discriminator: $class);
    }

    private function fallback(Throwable $cause): ?ErrorEvent
    {
        try {
            return self::describe($cause);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * What failed works again: its open errors are marked as recovered.
     */
    public function recover(string $source, ?string $operation = null, ?Model $about = null, ErrorEnd $by = ErrorEnd::Success): void
    {
        try {
            $uuid = $about?->getAttribute('uuid') ?? $about?->getKey();

            ErrorGroup::query()
                ->where('source', $source)
                ->where('operation', $operation)
                ->where('subject_uuid', $uuid === null ? null : (string) $uuid)
                ->whereNull('recovered_at')
                ->update(['recovered_at' => now(), 'recovered_by' => $by->value]);
        } catch (Throwable $e) {
            $this->diagnose($e);
        }
    }

    /**
     * Every open error about a record that the callback leaves in the query:
     * for successes that settle more than one operation.
     *
     * @param  Closure(Builder<ErrorGroup>): mixed  $narrow
     */
    public function recoverAbout(Model $about, Closure $narrow, ErrorEnd $by): void
    {
        try {
            $query = ErrorGroup::query()
                ->where('subject_type', class_basename($about))
                ->where('subject_uuid', (string) ($about->getAttribute('uuid') ?? $about->getKey()))
                ->whereNull('recovered_at');
            $narrow($query);
            $query->update(['recovered_at' => now(), 'recovered_by' => $by->value]);
        } catch (Throwable $e) {
            $this->diagnose($e);
        }
    }

    /**
     * A page or job that met the outage says nothing when it is over; the
     * health check of the service does. A query that is wrong keeps failing
     * with the database up, so only lost connections end here.
     *
     * @param  bool  $asked  an administrator had it checked: no quiet minutes to wait for
     */
    public function recoverOutage(ErrorCode $code, bool $asked = false): void
    {
        $this->recoverUnseen(['panel'], $asked ? now() : now()->subMinutes(self::OUTAGE_QUIET_MINUTES), ErrorEnd::Check, fn (Builder $query) => $query
            ->where('code', $code->value)
            ->when($code === ErrorCode::DatabaseFailed, fn (Builder $query) => $query->whereIn('summary', self::DATABASE_OUTAGES)));
    }

    /**
     * A message went out, so the mail server works again. One it refused says
     * something about its recipient or content: a message to somebody else
     * does not settle that.
     */
    public function mailDelivered(): void
    {
        $this->recoverUnseen(['panel'], now(), ErrorEnd::Success, fn (Builder $query) => $query
            ->where('code', ErrorCode::MailDeliveryFailed->value)
            ->where('summary', 'not like', 'Expected response code%'));
    }

    /**
     * Errors of pages, jobs and scripts that did not happen again for QUIET_HOURS.
     */
    public function recoverQuiet(): void
    {
        $this->recoverUnseen(self::WITHOUT_SUCCESS, now()->subHours(self::QUIET_HOURS), ErrorEnd::Quiet, fn (Builder $query) => $query);
    }

    /**
     * @param  list<string>  $sources
     * @param  Closure(Builder<ErrorGroup>): mixed  $narrow
     */
    private function recoverUnseen(array $sources, CarbonInterface $since, ErrorEnd $by, Closure $narrow): void
    {
        try {
            $query = ErrorGroup::query()->whereIn('source', $sources)->whereNull('recovered_at')->where('last_seen_at', '<=', $since);
            $narrow($query);
            $query->update(['recovered_at' => now(), 'recovered_by' => $by->value]);
        } catch (Throwable $e) {
            $this->diagnose($e);
        }
    }

    /**
     * @throws Throwable when the database does not take it
     */
    public function store(ErrorEvent $event): void
    {
        $group = DB::transaction(fn (): ?ErrorGroup => $this->write($event));

        if ($group !== null && $group->errorCode()->notifies($group->source)) {
            app(AdminNotifier::class)->errorRecorded($group);
        }
    }

    /**
     * Whether something was recorded while this command ran in its own process.
     */
    public function recordedByCommand(string $command, int $since): bool
    {
        try {
            return (int) Cache::get("errors:command:{$command}", 0) >= $since;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return ErrorGroup|null the group when this is a new occurrence of it
     */
    private function write(ErrorEvent $event): ?ErrorGroup
    {
        if (ErrorOccurrence::query()->where('event_uuid', $event->uuid)->exists()
            || ($event->key !== null && ErrorOccurrence::query()->where('event_key', $event->key)->exists())) {
            return null;
        }

        $fingerprint = $event->fingerprint();
        $at = $event->occurredAt();
        $group = ErrorGroup::query()->where('fingerprint', $fingerprint)->lockForUpdate()->first();

        if ($group === null) {
            if ($event->code !== ErrorCode::ErrorsDropped
                && ErrorGroup::query()->where('first_seen_at', '>=', now()->subHour())->count() >= self::NEW_GROUPS_PER_HOUR) {
                return $this->countDropped(1);
            }

            DB::table('error_groups')->insertOrIgnore([
                'uuid' => (string) Str::uuid(),
                'fingerprint' => $fingerprint,
                'code' => $event->code->value,
                'severity' => $event->code->severity(),
                'permission' => $event->permission,
                'source' => $event->source,
                'operation' => $event->operation,
                'first_seen_at' => $at,
            ]);
            $group = ErrorGroup::query()->where('fingerprint', $fingerprint)->lockForUpdate()->firstOrFail();
        }

        $lasting = $event->condition && $group->occurrences > 0 && $group->recovered_at === null;

        $group->forceFill([
            ...$event->subject,
            'summary' => $event->summary,
            'parameters' => $event->parameters,
            'last_seen_at' => $group->last_seen_at !== null && $group->last_seen_at->gt($at) ? $group->last_seen_at : $at,
        ]);

        // A state that still lasts was counted when it began.
        if ($lasting) {
            $group->forceFill(['observations' => $group->observations + 1])->save();

            return null;
        }

        $generation = $group->generation + 1;
        $opens = $group->occurrences === 0 || $group->recovered_at !== null;

        if ($group->recovered_at !== null) {
            $this->keepEpisode($group);
        }

        $group->forceFill([
            'occurrences' => $group->occurrences + 1,
            'generation' => $generation,
            // Only a new or recovered error opens again: ignored alerts return then, not on every repeat.
            'opened_generation' => $opens ? $generation : $group->opened_generation,
            'opened_at' => $opens ? $at : $group->opened_at,
            'observations' => 1,
            'recent_references' => self::withReference($group->recent_references, $event->correlation),
            'recovered_at' => null,
            'recovered_by' => null,
        ])->save();

        $samples = $group->samples();

        if (! (clone $samples)->where('occurred_at', '>', $at->copy()->subMinute())->exists()
            && (clone $samples)->where('occurred_at', '>', $at->copy()->subDay())->count() < self::SAMPLES_PER_DAY) {
            (new ErrorOccurrence)->forceFill([
                'error_group_id' => $group->id,
                'event_uuid' => $event->uuid,
                'event_key' => $event->key,
                'correlation_id' => $event->correlation,
                'release' => $event->release,
                'task_uuid' => $event->task,
                'stage' => $event->stage,
                'parameters' => $event->parameters,
                'sample' => $event->sample,
                'occurred_at' => $at,
            ])->save();
        }

        return $group;
    }

    /**
     * It is back: what is known about the time it was there before.
     */
    private function keepEpisode(ErrorGroup $group): void
    {
        (new ErrorEpisode)->forceFill([
            'error_group_id' => $group->id,
            'opened_at' => $group->opened_at,
            'ended_at' => $group->recovered_at,
            'ended_by' => $group->recovered_by,
            'last_seen_at' => $group->getOriginal('last_seen_at'),
            'occurrences' => $group->generation - $group->opened_generation + 1,
        ])->save();

        $kept = $group->episodes()->latest('id')->limit(self::EPISODES)->pluck('id');
        $group->episodes()->whereNotIn('id', $kept)->delete();
    }

    /**
     * Errors that got no entry of their own, counted on one that says so.
     */
    public function countDropped(int $count): ?ErrorGroup
    {
        $event = ErrorEvent::make(ErrorCode::ErrorsDropped, 'panel');

        // Both or neither: the count is tried again when it could not be saved.
        return DB::transaction(function () use ($event, $count): ?ErrorGroup {
            $group = $this->write($event);
            $group?->forceFill([
                'occurrences' => $group->occurrences + $count - 1,
                'parameters' => ['count' => (string) ($group->occurrences + $count - 1)],
            ])->save();

            return $group;
        });
    }

    /**
     * The latest references, also of occurrences that got no sample: each was
     * shown on an error page.
     */
    private static function withReference(?string $references, ?string $reference): ?string
    {
        if ($reference === null) {
            return $references;
        }

        $kept = array_diff(explode(' ', (string) $references), ['', $reference]);

        return implode(' ', array_slice([...$kept, $reference], -ErrorGroup::REFERENCES));
    }

    private function markCommand(string $command): void
    {
        try {
            Cache::put("errors:command:{$command}", now()->timestamp, 3600);
        } catch (Throwable) {
            // At worst the command's exit code is recorded as well.
        }
    }

    private function diagnose(Throwable $e): void
    {
        try {
            // Logged, never reported: that would come back here.
            Log::warning('An error could not be recorded in the error center.', ['reason' => ExceptionCodes::origin($e)]);
        } catch (Throwable) {
            // Nothing left to tell.
        }
    }
}

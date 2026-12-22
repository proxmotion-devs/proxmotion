<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;

/**
 * Follows what the queue worker and the scheduler run, and records the jobs
 * and commands that fail without an adapter of their own (docs/adr/0073 §1).
 */
final class ErrorSubscriber
{
    /** Commands that run others: what fails in them belongs to what they run. */
    private const array RUNNERS = ['queue:work', 'queue:listen', 'schedule:run', 'schedule:work', 'reverb:start', 'serve', 'test', 'tinker'];

    /** @var array<string, int> when each scheduled command started */
    private array $started = [];

    public function __construct(private readonly ErrorRecorder $errors) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(JobProcessing::class, fn (JobProcessing $event) => ErrorContext::startJob($event->job->resolveName()));
        $events->listen(JobProcessed::class, fn () => ErrorContext::endJob());
        $events->listen(JobFailed::class, $this->jobFailed(...));
        $events->listen(CommandStarting::class, fn (CommandStarting $event) => ErrorContext::startCommand(in_array($event->command, self::RUNNERS, true) ? null : $event->command));
        $events->listen(CommandFinished::class, fn () => ErrorContext::startCommand(null));
        $events->listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $event): void {
            $this->started[self::name($event->task)] = (int) now()->timestamp;
        });
        $events->listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event): void {
            if ($event->task->exitCode === 0) {
                $this->errors->recover('command', self::name($event->task));
            }
        });
        $events->listen(ScheduledTaskFailed::class, $this->commandFailed(...));
    }

    /**
     * The job's own failed() ran before: what it recorded is claimed already.
     */
    private function jobFailed(JobFailed $event): void
    {
        $e = $event->exception;

        if (! $this->errors->isClaimed($e)) {
            ErrorContext::startJob($event->job->resolveName());
            $this->errors->report($e);
        }
    }

    /**
     * A scheduled command runs in a process of its own. What that one
     * recorded itself says more than its exit code.
     */
    private function commandFailed(ScheduledTaskFailed $event): void
    {
        $e = $event->exception;
        $name = self::name($event->task);

        if ($this->errors->isClaimed($e)) {
            return;
        }

        if ($this->errors->recordedByCommand($name, $this->started[$name] ?? (int) now()->timestamp)) {
            $this->errors->claim($e);

            return;
        }

        $this->errors->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::ScheduledCommandFailed, 'command', $name,
            message: ExceptionCodes::message($e), parameters: ['command' => $name, 'exception' => class_basename($e)], discriminator: 'schedule'), $e);
    }

    private static function name(ScheduledEvent $task): string
    {
        // "'/usr/bin/php' 'artisan' usage:collect" or the name of a closure.
        if (is_string($task->command) && preg_match('/artisan[\'"]?\s+[\'"]?([\w:.-]+)/', $task->command, $match) === 1) {
            return $match[1];
        }

        return $task->description ?? 'closure';
    }
}

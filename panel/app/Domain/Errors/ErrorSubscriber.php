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
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Throwable;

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
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            ErrorContext::startJob($event->job->resolveName());
            WorkerActivity::started($event->connectionName);
        });
        $events->listen(JobProcessed::class, function (JobProcessed $event): void {
            ErrorContext::endJob();
            WorkerActivity::ended($event->connectionName);
        });
        $events->listen(JobFailed::class, $this->jobFailed(...));
        // An attempt that runs again is not a failure yet; the worker reports it after this event.
        $events->listen(JobReleasedAfterException::class, function (JobReleasedAfterException $event): void {
            WorkerActivity::ended($event->connectionName);

            if ($event->exception instanceof Throwable) {
                $this->errors->claim($event->exception);
            }
        });
        $events->listen(MessageSent::class, fn () => $this->errors->mailDelivered());
        $events->listen(CommandStarting::class, fn (CommandStarting $event) => ErrorContext::startCommand(in_array($event->command, self::RUNNERS, true) ? null : self::withModels($event->command, (string) $event->input)));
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
        WorkerActivity::ended($event->connectionName);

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
            return self::withModels($match[1], $task->command) ?? $match[1];
        }

        return $task->description ?? 'closure';
    }

    /**
     * model:prune is scheduled once per kind of record: each is an operation
     * of its own. Other arguments stay out, they may hold anything.
     */
    private static function withModels(?string $command, string $line): ?string
    {
        if ($command !== 'model:prune') {
            return $command;
        }

        preg_match_all('/--model=[\'"]?[\w\\\\]*?(\w+)(?![\w\\\\])/', $line, $models);

        return trim($command.' '.implode(', ', $models[1]));
    }
}

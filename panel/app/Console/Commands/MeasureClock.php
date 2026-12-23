<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Time\InternetClock;
use App\Support\Time\InternetTime;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Compares this host's clock with internet time (docs/adr/0077). */
#[Signature('clock:measure')]
#[Description('Compare this server\'s clock with internet time and correct the panel\'s own')]
class MeasureClock extends Command
{
    /** Seconds after which a measurement is repeated. */
    public const int EVERY = 300;

    /** Set while a failed measurement is not tried again: without internet it takes seconds. */
    private const string FAILED = 'clock:measure-failed';

    public function handle(): int
    {
        if (! InternetTime::enabled()) {
            InternetClock::erase();
            $this->components->info('Internet time is switched off on Panel settings. The panel follows this server\'s clock.');

            return self::SUCCESS;
        }

        if (! InternetTime::measure()) {
            Cache::put(self::FAILED, true, self::EVERY);

            // Not a failure of the panel: installations without internet access keep their own clock.
            $this->components->warn('No two time sources answered alike. The panel keeps the time it has.');

            return self::SUCCESS;
        }

        $this->components->info(sprintf('This server\'s clock is %+.1f seconds off (%s).', -(InternetClock::note()['offset_ms'] ?? 0) / 1000, InternetClock::note()['source'] ?? ''));

        return self::SUCCESS;
    }

    /** Whether the scheduler measures now: after five minutes, or at once when the clock was set. */
    public static function due(): bool
    {
        try {
            if (! InternetTime::enabled()) {
                return is_file(InternetClock::file()); // The last measurement goes once.
            }

            $age = InternetClock::age();

            return ($age === null || $age >= self::EVERY - 5) && ! Cache::has(self::FAILED);
        } catch (Throwable) {
            return false; // Without the database an exception here would stop the scheduler's other tasks too.
        }
    }
}

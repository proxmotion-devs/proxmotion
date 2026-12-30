<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Errors\ErrorEvent;
use App\Domain\Errors\ErrorRecorder;
use App\Domain\Errors\ErrorSpool;
use App\Domain\Errors\HealthErrors;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('errors:collect')]
#[Description('Record the errors that waited for the database and what System health observes in the error center (docs/adr/0073)')]
class CollectErrors extends Command
{
    public function handle(ErrorSpool $spool, ErrorRecorder $errors, HealthErrors $health): int
    {
        $result = $spool->replay(fn (ErrorEvent $event) => $errors->store($event));

        if ($result['dropped'] > 0) {
            try {
                $errors->countDropped($result['dropped']);
            } catch (Throwable) {
                // The database is still away: counted at the next try.
                $spool->keepDropped($result['dropped']);
            }
        }

        $health->collect();
        $this->components->info("Recorded {$result['replayed']} waiting errors.");

        return self::SUCCESS;
    }
}

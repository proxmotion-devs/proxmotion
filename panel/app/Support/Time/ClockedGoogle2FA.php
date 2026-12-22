<?php

declare(strict_types=1);

namespace App\Support\Time;

use Illuminate\Support\Carbon;
use PragmaRX\Google2FA\Google2FA;

/**
 * Checks two-factor codes against the panel's corrected time instead of the
 * host's clock, which refuses right codes once it is half a minute off.
 */
final class ClockedGoogle2FA extends Google2FA
{
    /** @return int */
    public function getTimestamp()
    {
        return intdiv(Carbon::now()->getTimestamp(), max(1, (int) $this->getKeyRegeneration()));
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Errors\ErrorEnd;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One earlier time an error was there, from when it opened until it was over
 * (docs/adr/0073 §2). The current one is on the ErrorGroup itself.
 *
 * @property int $id
 * @property int $error_group_id
 * @property Carbon|null $opened_at
 * @property Carbon|null $ended_at
 * @property ErrorEnd|null $ended_by
 * @property Carbon|null $last_seen_at
 * @property int $occurrences
 */
class ErrorEpisode extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'ended_at' => 'datetime',
            'ended_by' => ErrorEnd::class,
            'last_seen_at' => 'datetime',
            'occurrences' => 'integer',
        ];
    }

    /**
     * How long an error was there: until it was over, or until it was last
     * seen when nothing confirmed its end.
     */
    public static function length(?CarbonInterface $opened, ?CarbonInterface $ended, ?ErrorEnd $by, ?CarbonInterface $seen): ?string
    {
        $until = $by === ErrorEnd::Quiet ? $seen : $ended;

        return $opened === null || $until === null || $opened->diffInSeconds($until) < 1
            ? null
            : $opened->diffForHumans($until, ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'parts' => 2]);
    }
}

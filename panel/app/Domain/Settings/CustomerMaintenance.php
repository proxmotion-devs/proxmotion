<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Models\AuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Customer operations only (docs/adr/0078). Expiry never needs a write. */
final class CustomerMaintenance
{
    public const string KEY = 'customer_maintenance';

    /** @return array{active: bool, message: ?string, until: ?string} */
    public static function status(): array
    {
        $state = PanelSettings::maintenance();

        return self::active($state)
            ? ['active' => true, 'message' => $state['message'], 'until' => $state['until']]
            : ['active' => false, 'message' => null, 'until' => null];
    }

    /** @param array<string, mixed> $state */
    private static function active(array $state): bool
    {
        return ($state['active'] ?? false)
            && ($state['until'] === null || CarbonImmutable::parse($state['until'])->isAfter(now()));
    }

    /** False when it was already started with another message or end, which stay. */
    public static function change(bool $active, ?string $message, ?CarbonImmutable $until, User $actor, ?string $ip): bool
    {
        $done = DB::transaction(function () use ($active, $message, $until, $actor, $ip): bool {
            // Serialize switches and audit each transition once, even from two open tabs.
            $row = DB::table('settings')->where('key', self::KEY);
            $row->insertOrIgnore(['key' => self::KEY, 'value' => '{}']);
            $current = json_decode((string) $row->lockForUpdate()->value('value'), true, 512, JSON_THROW_ON_ERROR);
            $state = [
                'active' => $active,
                'message' => $active ? $message : null,
                'until' => $active ? $until?->utc()->toIso8601String() : null,
            ];
            if (self::active($current) === $active) {
                return ! $active || ($current['message'] === $state['message'] && $current['until'] === $state['until']);
            }

            $row->update(['value' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            AuditLog::record($active ? 'maintenance.started' : 'maintenance.ended', $actor, null, ['until' => $state['until']], $ip);

            return true;
        });

        PanelSettings::flush();

        return $done;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use App\Models\AuditLog;
use App\Models\ErrorGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "Resolved for me" (docs/adr/0073 §2): hides an error from one
 * administrator until it happens again. Others still see it.
 */
final class ErrorResolutions
{
    /**
     * @param  int  $generation  what the administrator saw: an error that happened again meanwhile stays open
     */
    public function resolve(ErrorGroup $group, User $admin, int $generation, ?string $ip): void
    {
        $generation = min($generation, $group->generation);

        DB::transaction(function () use ($group, $admin, $generation, $ip): void {
            DB::table('error_resolutions')->updateOrInsert(
                ['user_id' => $admin->id, 'error_group_id' => $group->id],
                ['generation' => $generation, 'resolved_at' => now()],
            );
            AuditLog::record('error.resolved', $admin, null, ['error' => $group->uuid, 'code' => $group->code, 'subject' => $group->subject_label, 'generation' => $generation], $ip);
        });
    }

    public function reopen(ErrorGroup $group, User $admin, ?string $ip): void
    {
        DB::transaction(function () use ($group, $admin, $ip): void {
            $deleted = DB::table('error_resolutions')->where('user_id', $admin->id)->where('error_group_id', $group->id)->delete();

            if ($deleted > 0) {
                AuditLog::record('error.reopened', $admin, null, ['error' => $group->uuid, 'code' => $group->code, 'subject' => $group->subject_label], $ip);
            }
        });
    }
}

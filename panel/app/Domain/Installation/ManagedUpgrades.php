<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use App\Enums\Permission;
use App\Jobs\SubmitHostUpgrade;
use App\Models\AuditLog;
use App\Models\HostUpgrade;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManagedUpgrades
{
    public function __construct(private UpgradePreflight $preflight, private PanelUpdates $updates) {}

    public function ready(User $user, string $target, string $channel, int $confirmedAt): bool
    {
        return $user->hasPermission(Permission::UpdatesManage) && $user->hasUnrestrictedScope()
            && $user->disabled_at === null && $confirmedAt >= now()->subMinutes(5)->timestamp && $confirmedAt <= now()->timestamp
            && config('proxmotion.compose_version') === null
            && $this->preflightPassed($target, $channel);
    }

    /** Every check of the Update Center passes for this target (ADR 0069). */
    protected function preflightPassed(string $target, string $channel): bool
    {
        return array_filter($this->preflight->check($target, $this->updates->newerVersions($channel)), fn (array $check): bool => $check['status'] !== 'ok') === [];
    }

    public function queue(User $user, string $target, string $channel, string $plan, int $confirmedAt): void
    {
        Cache::lock('host-upgrade:submit', 15)->block(2, function () use ($user, $target, $channel, $plan, $confirmedAt): void {
            if (! $this->ready($user, $target, $channel, $confirmedAt) || HostUpgrade::query()->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['target' => __('Managed upgrade checks did not pass.')]);
            }
            $upgrade = new HostUpgrade;
            $upgrade->forceFill(['uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'target' => $target, 'plan' => $plan, 'channel' => $channel, 'confirmed_at' => $confirmedAt, 'status' => 'queued'])->save();
            AuditLog::record('panel.upgrade_requested', $user, null, ['target' => $target, 'operation' => $plan]);
            SubmitHostUpgrade::dispatch($upgrade->id);
        });
    }
}

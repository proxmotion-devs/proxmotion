<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Access\AccessScope;
use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\ExtensionProcess;
use App\Domain\Extensions\Modules;
use App\Domain\Extensions\ModuleServices;
use App\Domain\Extensions\ModuleStore;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Extension;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class ConfigureModule implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(private readonly int $id, private readonly int $owner, private readonly string $approval) {}

    public function handle(Modules $modules, ExtensionPackages $packages, ExtensionProcess $process): void
    {
        $extension = Extension::query()->installed()->whereNull('disabled_at')->where('module_job', $this->approval)->find($this->id);
        $user = User::query()->find($this->owner);
        if (! $extension || ! $user || $user->isDisabled() || ! $user->isOwner() || ! $extension->admits($user) ||
            ! $user->hasPermission(Permission::ModulesUse) || ! $user->hasPermission(Permission::ModulesAct)) {
            return;
        }
        if (Extension::query()->whereKey($this->id)->where('module_job', $this->approval)->update(['module_job' => null]) !== 1) {
            return;
        }
        $status = 502;
        try {
            $manifest = $modules->open($extension)->manifest;
            $module = $manifest->module ?? abort(404);
            $name = $module->onConfigure ?? abort(404);
            $services = new ModuleServices($user, $module, new ModuleStore($extension, $user->id), true);
            $answer = AccessScope::using(AccessScope::for($user), fn () => $process->call(
                $packages->path($extension->key, $manifest->version), $manifest, $services,
                ['name' => $name, 'manage' => true, 'params' => []], 'POST', ['event' => 'configured'],
            ));
            $status = $answer['status'];
        } catch (Throwable) {
            // Keep module output and private input out of the activity log.
        }
        AuditLog::record('module.configured', $user, $extension, ['module' => $extension->key, 'result' => $status], result: $status >= 200 && $status < 300 ? 'succeeded' : 'failed');
    }
}

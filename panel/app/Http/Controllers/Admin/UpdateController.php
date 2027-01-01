<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Installation\AgentClient;
use App\Domain\Installation\ComponentChecks;
use App\Domain\Installation\HostAdvisories;
use App\Domain\Installation\ManagedUpgrades;
use App\Domain\Installation\PanelUpdates;
use App\Domain\Installation\ProductNotices;
use App\Domain\Installation\ReleaseCatalog;
use App\Domain\Installation\UpgradePreflight;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\StartHostUpgradeRequest;
use App\Jobs\RefreshProductNotices;
use App\Models\AuditLog;
use App\Models\HostUpgrade;
use App\Models\PanelUpgrade;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class UpdateController extends Controller
{
    /**
     * The Update Center (docs/adr/0069): versions, the checks before an
     * upgrade to the chosen one, the command and the upgrade history.
     */
    public function index(Request $request, #[CurrentUser] User $user, PanelUpdates $updates, UpgradePreflight $preflight, AgentClient $agent, HostAdvisories $host): Response
    {
        $page = $updates->page();
        $channel = $request->query('channel');
        $channel = is_string($channel) && isset(ReleaseCatalog::CHANNELS[$channel]) ? $channel : (is_string($page['channel']) ? $page['channel'] : 'stable');
        $eligible = $updates->newerVersions($channel);
        $target = $request->query('target');
        $target = is_string($target) && $target !== '' ? $target : ($eligible[0] ?? null);

        return Inertia::render('admin/Updates', [
            ...$page,
            'vulnerabilities' => app(ComponentChecks::class)->page(),
            'productNotices' => fn () => ProductNotices::page($user),
            'hostSoftware' => $host->page($request),
            'target' => $target,
            'agentPlan' => Inertia::defer(fn (): array => $agent->plan($target)),
            'hostUpgrade' => HostUpgrade::query()->latest('id')->first(['target', 'status', 'observation']),
            'preflight' => Inertia::defer(fn (): array => $preflight->check($target, $eligible)),
            'upgrades' => PanelUpgrade::query()->latest('id')->limit(20)->get()->map(fn (PanelUpgrade $upgrade): array => [
                'id' => $upgrade->id,
                'from' => $upgrade->from_version,
                'to' => $upgrade->to_version,
                'status' => $upgrade->status,
                'migrations' => $upgrade->migrations,
                'backup' => $upgrade->backup_uuid,
                'error' => $upgrade->error,
                'started_at' => $upgrade->started_at->toIso8601String(),
                'finished_at' => $upgrade->finished_at?->toIso8601String(),
            ])->all(),
            'can' => ['backup' => $user->hasPermission(Permission::PanelBackupsManage), 'monitoring' => $user->hasPermission(Permission::SettingsView) ? route('admin.settings.edit', 'monitoring', false) : null],
        ]);
    }

    public function install(StartHostUpgradeRequest $request, #[CurrentUser] User $user, ManagedUpgrades $managed): RedirectResponse
    {
        $request->session()->put('auth.password_confirmed_at', now()->timestamp);
        $managed->queue($user, $request->string('target')->toString(), $request->string('channel')->toString(), $request->string('plan')->toString(), (int) $request->session()->get('auth.password_confirmed_at'));

        return to_route('admin.updates.index');
    }

    public function check(Request $request, #[CurrentUser] User $user, PanelUpdates $updates): RedirectResponse
    {
        if ($request->boolean('security_only')) {
            if (! PanelSettings::get('component_checks')) {
                $this->toast('error', 'Component checks are off.');

                return back();
            }
            if ($request->has('catalog_product')) {
                $product = $request->validate(['catalog_product' => ['required', 'string', Rule::in(array_keys(ProductNotices::PRODUCTS))]])['catalog_product'];
                RefreshProductNotices::dispatch($product);
                AuditLog::record('panel.catalog_requested', $user, null, ['product' => $product], $request->ip());
                $this->toast('success', 'Security checks queued. Refresh results shortly.');

                return back();
            }
            Artisan::queue('components:check');
            Artisan::queue('advisories:check');
            AuditLog::record('panel.security_checks_queued', $user, null, [], $request->ip());
            $this->toast('success', 'Security checks queued. Refresh results shortly.');

            return back();
        }

        $releases = $updates->check();
        $ok = app(ComponentChecks::class)->check() && $releases;
        // May take a minute the first time, so in the queue.
        Artisan::queue('advisories:check');
        AuditLog::record('panel.updates_checked', $user, null, ['success' => $ok], $request->ip());
        if ($ok) {
            $this->toast('success', 'Update check complete.');
        } else {
            $this->toast('error', 'Update check failed or already running. Try again later.');
        }

        return to_route('admin.updates.index');
    }
}

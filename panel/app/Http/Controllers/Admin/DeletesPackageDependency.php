<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\FirewallRuleset;
use App\Models\OsTemplate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

trait DeletesPackageDependency
{
    /** Removing a package's last template would silently allow every template (ADR 0040). */
    private function deleteIfUnused(Request $request, FirewallRuleset|OsTemplate $item): RedirectResponse
    {
        $packages = $item->packages()->count();
        if ($packages > 0) {
            $message = $item instanceof OsTemplate
                ? ':count packages use this OS template. Remove it from them first.'
                : ':count packages use this rule set. Remove it from them first.';
            $this->toast('error', $message, ['count' => (string) $packages]);

            return back();
        }

        $template = $item instanceof OsTemplate;
        AuditLog::record($template ? 'os_template.deleted' : 'firewall_ruleset.deleted', $request->user(), $item, ['name' => $item->name], $request->ip());
        $item->delete();
        $this->toast('success', $template ? 'OS template deleted.' : 'Firewall rule set deleted.');

        return to_route($template ? 'admin.os-templates.index' : 'admin.firewall-rulesets.index');
    }
}

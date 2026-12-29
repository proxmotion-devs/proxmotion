<?php

declare(strict_types=1);

namespace App\Domain\Servers;

use App\Domain\Apps\OrderedAppOptions;
use App\Domain\Infrastructure\OsIcons;
use App\Models\OsTemplate;
use App\Models\Server;

/**
 * What the reinstall dialog offers: the OS templates the server can use,
 * the one it runs now (chosen first, so a reinstall keeps its system unless
 * someone picks another), and the apps that can come with the new system
 * (docs/adr/0016 §5).
 */
final class ReinstallOptions
{
    /**
     * @return array{osTemplates: list<array{value: string, label: string, icon: array{url: string|null, fallback: string|null}}>, current: string|null, apps: list<array{slug: string, name: string, os_templates: list<string>, inputs: list<array<string, mixed>>}>}
     */
    public static function for(Server $server): array
    {
        $templates = app(ServerReinstaller::class)->eligibleTemplates($server)->load('osVersion.operatingSystem');

        return [
            'osTemplates' => array_values($templates
                ->map(fn (OsTemplate $template) => [
                    'value' => $template->uuid,
                    // Only servers without a billing system are offered inactive ones; they become test servers (docs/adr/0024 §8).
                    'label' => $template->is_active ? $template->name : $template->name.' ('.__('inactive, makes it a test server').')',
                    'icon' => OsIcons::forTemplate($template),
                ])
                ->all()),
            // Null when its template is gone or no longer offered to it.
            'current' => $templates->firstWhere('id', $server->os_template_id)?->uuid,
            'apps' => app(OrderedAppOptions::class)->for($templates, $server),
        ];
    }
}

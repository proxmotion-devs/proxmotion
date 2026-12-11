<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Installation\SetupProgress;
use App\Domain\Settings\PanelSettings;
use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Help page: the setup order with what is already done, and short
 * how-tos for the pages administrators ask about most.
 */
class HelpController extends Controller
{
    public function __invoke(SetupProgress $setup): Response
    {
        return Inertia::render('admin/Help', [
            'setup' => $setup->steps(),
            'docsUrl' => self::docsUrl(PanelSettings::get('docs_url')),
        ]);
    }

    /**
     * The documentation address as a link: only https (PROXMOTION_DOCS_URL of .env
     * is not checked like the settings form, and a javascript: link would run here).
     */
    public static function docsUrl(mixed $url): ?string
    {
        return is_string($url) && strlen($url) <= 2048 && filter_var($url, FILTER_VALIDATE_URL) !== false && str_starts_with(strtolower($url), 'https://')
            ? $url
            : null;
    }
}

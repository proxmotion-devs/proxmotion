<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Dashboard\Attention;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

/**
 * Ignores an item of the dashboard's "Needs attention" until what it counts
 * changes, or shows it again (App\Domain\Dashboard\Attention).
 */
class DashboardAttentionController extends Controller
{
    public function store(string $item, Attention $attention, #[CurrentUser] User $admin): RedirectResponse
    {
        if ($attention->dismiss($admin, $item)) {
            $this->toast('success', 'Ignored until something new comes up.');
        }

        return to_route('admin.dashboard');
    }

    public function destroy(string $item, Attention $attention, #[CurrentUser] User $admin): RedirectResponse
    {
        $attention->restore($admin, $item);

        return to_route('admin.dashboard');
    }
}

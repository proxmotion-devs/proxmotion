<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Settings\CustomerMaintenance;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CustomerMaintenanceRequest;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

final class CustomerMaintenanceController extends Controller
{
    public function __invoke(CustomerMaintenanceRequest $request, #[CurrentUser] User $user): RedirectResponse
    {
        $active = $request->boolean('active');
        $changed = CustomerMaintenance::change($active, $request->validated('message'), $request->until(), $user, $request->ip());

        if (! $changed) {
            $this->toast('error', 'Customer maintenance is already active. End it first to change the message or end time.');
        } elseif ($active) {
            $this->toast('success', 'Customer maintenance started.');
        } else {
            $this->toast('success', 'Customer maintenance ended.');
        }

        return back();
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Energy\EnergyOverview;
use App\Domain\Energy\EnergyPeriod;
use App\Domain\Energy\EnergyRecorder;
use App\Domain\Energy\Tariffs;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\EnergyTariffRequest;
use App\Models\AuditLog;
use App\Models\EnergyTariff;
use App\Models\ExtensionDevice;
use App\Models\User;
use App\Support\Time\PanelTime;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class EnergyController extends Controller
{
    public function index(Request $request, EnergyOverview $overview, #[CurrentUser] User $user): Response
    {
        $input = $request->validate([
            'period' => ['sometimes', 'string', Rule::in(EnergyPeriod::CHOICES)],
            'from' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d'],
            'to' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.PanelTime::local(now())->toDateString()],
        ]);
        $period = EnergyPeriod::make($input['period'] ?? 'month', $input['from'] ?? null, $input['to'] ?? null);

        return Inertia::render('admin/energy/Index', $overview->page($period, $user->hasPermission(Permission::EnergyManage)));
    }

    public function source(Request $request, ExtensionDevice $device, #[CurrentUser] User $user): RedirectResponse
    {
        $choice = $request->validate(['source' => ['required', 'string', 'max:81']])['source'];
        DB::transaction(function () use ($device, $user, $choice, $request): void {
            $current = ExtensionDevice::query()->inScope()->lockForUpdate()->findOrFail($device->id);
            if (! in_array($choice, ['auto', 'none'], true) && EnergyRecorder::selected($choice, $current->metrics ?? []) === null) {
                throw ValidationException::withMessages(['source' => __('Choose an available energy or input power figure.')]);
            }
            if ($current->energy_source !== $choice) {
                $before = $current->energy_source;
                $current->forceFill(['energy_source' => $choice, ...EnergyRecorder::BOUNDARY, 'claimed_until' => null])->save();
                AuditLog::record('energy.source_changed', $user, $current, ['before' => $before, 'after' => $choice], $request->ip());
            }
        });
        $this->toast('success', 'Energy source saved.');

        return back();
    }

    public function store(EnergyTariffRequest $request, #[CurrentUser] User $user): RedirectResponse
    {
        Tariffs::change($user, null, $request->validated(), false, $request->ip());
        $this->toast('success', 'Tariff added.');

        return back();
    }

    public function update(EnergyTariffRequest $request, EnergyTariff $tariff, #[CurrentUser] User $user): RedirectResponse
    {
        Tariffs::change($user, $tariff, $request->validated(), $request->boolean('confirm'), $request->ip());
        $this->toast('success', 'Tariff updated.');

        return back();
    }

    public function destroy(Request $request, EnergyTariff $tariff, #[CurrentUser] User $user): RedirectResponse
    {
        $request->validate(['confirm' => ['sometimes', 'boolean']]);
        Tariffs::change($user, $tariff, null, $request->boolean('confirm'), $request->ip());
        $this->toast('success', 'Tariff deleted.');

        return back();
    }
}

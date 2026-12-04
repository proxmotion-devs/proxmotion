<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ContainerTemplateRequest;
use App\Models\AuditLog;
use App\Models\ContainerTemplate;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ContainerTemplateController extends Controller
{
    public function store(ContainerTemplateRequest $request, #[CurrentUser] User $admin): RedirectResponse
    {
        return $this->save($request, new ContainerTemplate, $admin, 'container_template.created');
    }

    public function update(ContainerTemplateRequest $request, ContainerTemplate $containerTemplate, #[CurrentUser] User $admin): RedirectResponse
    {
        return $this->save($request, $containerTemplate, $admin, 'container_template.updated');
    }

    public function destroy(Request $request, ContainerTemplate $containerTemplate, #[CurrentUser] User $admin): RedirectResponse
    {
        DB::transaction(function () use ($containerTemplate, $admin, $request) {
            AuditLog::record('container_template.deleted', $admin, $containerTemplate, ['name' => $containerTemplate->name], $request->ip());
            $containerTemplate->delete();
        });

        $this->toast('success', 'LXC template deleted.');

        return to_route('admin.os-templates.index', ['section' => 'lxc']);
    }

    private function save(ContainerTemplateRequest $request, ContainerTemplate $template, User $admin, string $event): RedirectResponse
    {
        DB::transaction(function () use ($request, $template, $admin, $event) {
            if ($template->exists) {
                $template = ContainerTemplate::query()->lockForUpdate()->findOrFail($template->id);
            }

            $template->fill($request->safe()->except('archive_ids'))->save();
            $ids = $request->array('archive_ids');
            $template->archives()->sync($ids);
            AuditLog::record($event, $admin, $template, [...$template->only(['name', 'operating_system_version_id', 'is_active']), 'archive_ids' => $ids], $request->ip());
        });

        $this->toast('success', 'LXC template saved.');

        return to_route('admin.os-templates.index', ['section' => 'lxc']);
    }
}

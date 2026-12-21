<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Infrastructure\TemplateCopier;
use App\Http\Controllers\Controller;
use App\Models\Node;
use App\Models\ProxmoxTemplate;
use App\Models\TemplateCopy;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Copies a VM template to another node of its cluster (TemplateCopier).
 */
class TemplateCopyController extends Controller
{
    public function abandon(Request $request, TemplateCopy $templateCopy, TemplateCopier $copier, #[CurrentUser] User $admin): RedirectResponse
    {
        try {
            $copier->abandon($templateCopy, $admin, $request->ip());
        } catch (ProvisioningException $e) {
            throw ValidationException::withMessages(['copy' => $e->translatedMessage()]);
        }

        $this->toast('info', 'Abandoning the template copy…');

        return back();
    }

    public function store(Request $request, ProxmoxTemplate $proxmoxTemplate, TemplateCopier $copier, #[CurrentUser] User $admin): RedirectResponse
    {
        $data = $request->validate([
            'node' => ['required', 'string', 'uuid'],
            'storage' => ['required', 'string', 'max:255'],
        ]);

        $node = Node::query()->inScope()->where('uuid', $data['node'])->where('cluster_id', $proxmoxTemplate->cluster_id)->first()
            ?? throw ValidationException::withMessages(['node' => __('Choose a node of the template\'s cluster.')]);
        $storage = $node->storages()->where('name', $data['storage'])->first();

        try {
            $copy = $copier->start($proxmoxTemplate, $node, $storage ?? throw new ProvisioningException('Choose a storage of the node that takes VM disks.'), $admin, $request->ip());
        } catch (ProvisioningException $e) {
            throw ValidationException::withMessages(['copy' => $e->translatedMessage()]);
        }

        $this->toast('success', 'Copying template :vmid to :node as :new…', ['vmid' => (string) $proxmoxTemplate->vmid, 'node' => $node->name, 'new' => (string) $copy->vmid]);

        return back();
    }
}

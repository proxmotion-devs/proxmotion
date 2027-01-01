<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\TargetsServer;
use App\Rules\TypedHostname;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Deleting a server from its admin page: the hostname typed again as
 * confirmation, like reinstalls and rebuilds, because the VM, its disks and
 * its addresses are gone for good (AGENTS.md §7.8). Also for servers of a
 * billing system; the billing API terminates without it.
 */
class DestroyServerRequest extends FormRequest
{
    use TargetsServer;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $server = $this->targetServer();

        return [
            'node_gone' => ['sometimes', 'boolean'],
            'confirm_hostname' => ['required', 'string', new TypedHostname($server->hostname)],
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->routeIs('admin.servers.destroy')
            ? route('admin.servers.show', $this->targetServer())
            : parent::getRedirectUrl();
    }
}

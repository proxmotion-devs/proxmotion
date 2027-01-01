<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Http\Requests\Concerns\TargetsServer;
use App\Rules\TypedHostname;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Rebuild from scratch (docs/adr/0032 §7): the hostname typed again as
 * confirmation, because the server's VM and its disks are deleted.
 */
class RebuildRequest extends FormRequest
{
    use TargetsServer;

    /**
     * Checked before validation.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('rebuild', $this->targetServer()) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $server = $this->targetServer();

        return [
            'confirm_hostname' => ['required', 'string', new TypedHostname($server->hostname)],
        ];
    }
}

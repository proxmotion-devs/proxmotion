<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\TargetsServer;
use App\Rules\TypedHostname;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Reset after trial (docs/adr/0018 §7): the test server is rolled back to
 * its "trial base" snapshot or reinstalled, wiping its disks, so the
 * hostname is typed again as confirmation, like a reinstall.
 */
class TrialResetRequest extends FormRequest
{
    use TargetsServer;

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

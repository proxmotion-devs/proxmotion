<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\ContainerArchive;
use App\Models\OperatingSystemVersion;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ContainerTemplateRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'operating_system_version_id' => ['required', 'integer', 'exists:operating_system_versions,id'],
            'is_active' => ['required', 'boolean'],
            'archive_ids' => ['required', 'array', 'list'],
            'archive_ids.*' => ['required', 'integer', 'distinct', 'exists:container_archives,id'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $version = OperatingSystemVersion::query()->with('operatingSystem')->find($this->integer('operating_system_version_id'));
            if ($version === null || ! $version->operatingSystem->supportsContainers()) {
                $validator->errors()->add('operating_system_version_id', __('Choose a Linux operating system version.'));
            }

            $archives = ContainerArchive::query()->with('storage')->findMany($this->array('archive_ids'));
            if ($archives->map(fn (ContainerArchive $archive) => $archive->storage->node_id)->duplicates()->isNotEmpty()) {
                $validator->errors()->add('archive_ids', __('Choose at most one archive per node.'));
            }
        }];
    }
}

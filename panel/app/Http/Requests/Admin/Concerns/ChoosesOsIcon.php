<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Concerns;

use App\Domain\Infrastructure\OsIcons;
use App\Models\OperatingSystem;
use App\Models\OsTemplate;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * The icon of a system or OS template (docs/adr/0114). Without
 * `icon_source` in the request the icon stays as it is.
 */
trait ChoosesOsIcon
{
    /** @var array{extension: string, bytes: string}|null */
    private ?array $icon = null;

    /** @return array<string, array<mixed>> */
    private function iconRules(): array
    {
        return [
            'icon_source' => ['sometimes', 'nullable', 'string', Rule::in(OsIcons::SOURCES)],
            'icon_value' => match ($this->input('icon_source')) {
                'preset' => ['required', 'string', Rule::in(array_keys(OsIcons::PRESETS))],
                'url' => ['required', 'string', 'max:500', 'url:https'],
                default => ['nullable'],
            },
            'icon_file' => ['nullable', 'file', 'max:512'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['icon_value.url' => __('Enter an address that starts with https://.')];
    }

    private function checkIcon(Validator $validator, OperatingSystem|OsTemplate|null $current): void
    {
        if ($this->input('icon_source') !== 'upload' || $validator->errors()->has('icon_file')) {
            return;
        }
        $file = $this->file('icon_file');

        if ($file instanceof UploadedFile) {
            $this->icon = OsIcons::prepare($file);
            if ($this->icon === null) {
                $validator->errors()->add('icon_file', __('Choose an SVG, or a PNG or WebP between 16 and 1024 pixels.'));
            }
        } elseif ($current?->icon_source !== 'upload') {
            $validator->errors()->add('icon_file', __('Choose a picture.'));
        }
    }

    /**
     * The columns to save; an uploaded picture is stored now.
     *
     * @return array{icon_source?: string|null, icon_value?: string|null}
     */
    public function iconData(): array
    {
        $source = $this->input('icon_source');

        if (! $this->has('icon_source')) {
            return [];
        }
        if ($source === 'upload') {
            if ($this->icon === null) {
                return [];
            }
            $file = OsIcons::store($this->icon) ?? throw ValidationException::withMessages(['icon_file' => __('The image could not be stored. Check that storage/ is writable.')]);

            return ['icon_source' => 'upload', 'icon_value' => $file];
        }

        return $source === null
            ? ['icon_source' => null, 'icon_value' => null]
            : ['icon_source' => $this->string('icon_source')->toString(), 'icon_value' => $this->string('icon_value')->toString()];
    }
}

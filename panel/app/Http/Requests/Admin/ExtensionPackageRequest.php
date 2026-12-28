<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Extensions\ExtensionCatalog;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

final class ExtensionPackageRequest extends FormRequest
{
    /**
     * Either an uploaded package or one of the catalog, "id@version".
     *
     * @return array<string, string|list<string>>
     */
    public function rules(): array
    {
        $rules = ['package' => 'required_without:listed|prohibits:listed|file|extensions:proxext,zip|max:8192', 'listed' => ['string', 'regex:/\A[a-z][a-z0-9-]{1,62}@[0-9][0-9a-z.-]{0,31}\z/']];

        return $this->routeIs('admin.extensions.store')
            ? [...$rules, 'digest' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'], 'trusted' => 'boolean', 'expansion' => 'boolean', 'from' => 'nullable|string|max:32']
            : $rules;
    }

    /**
     * The path of the package, downloaded when it is one of the catalog.
     *
     * @template T
     *
     * @param  Closure(string): T  $work
     * @return T
     */
    public function withPackage(ExtensionCatalog $catalog, Closure $work): mixed
    {
        $file = $this->file('package');
        if ($file instanceof UploadedFile) {
            return $work((string) $file->getRealPath());
        }
        [$id, $version] = explode('@', $this->string('listed')->toString(), 2);

        return $catalog->package($id, $version, $work);
    }
}

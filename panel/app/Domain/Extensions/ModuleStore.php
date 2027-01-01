<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Models\Extension;
use App\Models\ModuleValue;
use Illuminate\Support\Facades\DB;

final readonly class ModuleStore
{
    public function __construct(public Extension $extension, private int $userId) {}

    /** @return list<string> */
    public function keys(): array
    {
        return array_values($this->extension->moduleValues()->where('user_id', $this->userId)->orderBy('key')->orderBy('id')->pluck('key')->all());
    }

    private static function keyHash(string $key): string
    {
        abort_unless(preg_match('/\A[^\x00-\x1f\x7f]{1,100}\z/u', $key) === 1, 422);

        return hash('sha256', $key);
    }

    public function get(string $key): mixed
    {
        $value = $this->extension->moduleValues()->where('user_id', $this->userId)->where('key_hash', self::keyHash($key))->value('value');

        return $value === null ? null : json_decode($value, true, 64, JSON_THROW_ON_ERROR);
    }

    public function change(string $key, mixed $value, bool $delete): void
    {
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $bytes = strlen($json);
        abort_if($bytes > 65536, 422);

        DB::transaction(function () use ($key, $json, $bytes, $delete): void {
            // All writers lock the extension first, including uninstall. An old process cannot write into a new version.
            $extension = Extension::query()->installed()->whereNull('disabled_at')
                ->where('current_version_id', $this->extension->current_version_id)->lockForUpdate()->find($this->extension->id) ?? abort(404);
            $hash = self::keyHash($key);
            $row = $extension->moduleValues()->where('user_id', $this->userId)->where('key_hash', $hash)->first();
            if ($delete) {
                $row?->delete();

                return;
            }

            abort_if($row === null && $extension->moduleValues()->where('user_id', $this->userId)->count() >= 1000, 422);
            abort_if($extension->moduleValues()->where('user_id', $this->userId)->sum('bytes') - ($row->bytes ?? 0) + $bytes > 8388608, 422);
            ($row ?? new ModuleValue)->forceFill([
                'extension_id' => $extension->id, 'user_id' => $this->userId, 'key' => $key, 'key_hash' => $hash, 'value' => $json, 'bytes' => $bytes,
            ])->save();
        });
    }
}

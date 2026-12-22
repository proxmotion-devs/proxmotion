<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->change(true);
    }

    public function down(): void
    {
        $this->change(false);
    }

    private function change(bool $grant): void
    {
        // Owner always has every permission. Preserve custom roles and individual overrides.
        foreach (DB::table('roles')->where('is_system', true)->where('is_owner', false)->get() as $role) {
            $held = json_decode($role->permissions ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            if ($grant && ! in_array('settings.manage', $held, true)) {
                continue;
            }

            $permissions = $grant ? array_unique([...$held, 'maintenance.manage']) : array_diff($held, ['maintenance.manage']);
            DB::table('roles')->where('id', $role->id)->update([
                'permissions' => json_encode(array_values($permissions), JSON_THROW_ON_ERROR),
            ]);
        }
    }
};

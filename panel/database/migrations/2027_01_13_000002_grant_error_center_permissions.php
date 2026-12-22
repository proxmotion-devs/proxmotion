<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Built-in roles created before the error center (docs/adr/0073) get its
 * permissions. Every error also needs the permission of the record it is
 * about, so this shows nobody anything new. Roles made by administrators
 * stay as they are.
 */
return new class extends Migration
{
    private const array GRANTS = [
        'System administrator' => ['errors.view', 'errors.resolve'],
        'Technical support' => ['errors.view', 'errors.resolve'],
        'Network administrator' => ['errors.view', 'errors.resolve'],
        'Read only' => ['errors.view'],
        'Auditor' => ['errors.view'],
    ];

    public function up(): void
    {
        $this->change(fn (array $held, array $granted): array => array_values(array_unique([...$held, ...$granted])));
    }

    public function down(): void
    {
        $this->change(fn (array $held, array $granted): array => array_values(array_diff($held, $granted)));
    }

    private function change(Closure $change): void
    {
        foreach (self::GRANTS as $name => $granted) {
            $role = DB::table('roles')->where('name', $name)->where('is_system', true)->where('is_owner', false)->first(['id', 'permissions']);

            if ($role !== null) {
                DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($change(json_decode($role->permissions, true) ?: [], $granted))]);
            }
        }
    }
};

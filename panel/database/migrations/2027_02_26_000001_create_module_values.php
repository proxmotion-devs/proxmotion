<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array PERMISSIONS = ['modules.use', 'modules.act'];

    public function up(): void
    {
        Schema::create('module_values', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('extension_id')->constrained()->cascadeOnDelete();
            $table->string('key', 100);
            // Names are case sensitive even on a case insensitive database.
            $table->char('key_hash', 64);
            $table->mediumText('value');
            $table->unsignedInteger('bytes');
            $table->unique(['extension_id', 'key_hash']);
        });

        $this->permissions(true);
    }

    public function down(): void
    {
        $this->permissions(false);
        Schema::dropIfExists('module_values');
    }

    private function permissions(bool $grant): void
    {
        // Owner always has every permission.
        foreach (DB::table('roles')->where('is_system', true)->where('name', 'System administrator')->get() as $role) {
            $held = json_decode($role->permissions ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            $permissions = $grant ? array_unique([...$held, ...self::PERMISSIONS]) : array_diff($held, self::PERMISSIONS);
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode(array_values($permissions), JSON_THROW_ON_ERROR)]);
        }
    }
};

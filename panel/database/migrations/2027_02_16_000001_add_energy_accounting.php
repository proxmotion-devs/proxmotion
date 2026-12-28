<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array PERMISSIONS = ['energy.view', 'energy.manage'];

    public function up(): void
    {
        Schema::table('extension_devices', function (Blueprint $table): void {
            $table->string('energy_source', 81)->default('auto');
            $table->string('energy_key', 80)->nullable();
            $table->string('energy_unit', 4)->nullable();
            $table->unsignedBigInteger('energy_version')->nullable();
            $table->string('energy_value', 48)->nullable();
            $table->dateTime('energy_at')->nullable();
        });

        Schema::create('energy_hours', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('extension_device_id')->constrained()->cascadeOnDelete();
            $table->dateTime('starts_at')->index();
            $table->string('method', 9);
            // Scaled integer text keeps the same precision even on SQLite.
            $table->string('kwh_units', 48);
            $table->unsignedSmallInteger('seconds');
            $table->boolean('reset');
            $table->boolean('gap');
            $table->boolean('uncertain');
            $table->unique(['extension_device_id', 'starts_at', 'method']);
        });

        Schema::create('energy_tariffs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('location_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->nullable()->constrained()->cascadeOnDelete();
            $table->date('valid_from');
            $table->string('timezone', 64);
            $table->dateTime('starts_at');
            $table->char('currency', 3);
            $table->string('price', 20);
            $table->string('vat', 10);
            $table->boolean('inclusive');
            $table->unsignedTinyInteger('billing_day');
            $table->unique(['location_id', 'valid_from']);
            $table->unique(['node_id', 'valid_from']);
            $table->timestamps();
        });

        $this->roles(true);
    }

    public function down(): void
    {
        $this->roles(false);
        Schema::dropIfExists('energy_tariffs');
        Schema::dropIfExists('energy_hours');
        Schema::table('extension_devices', function (Blueprint $table): void {
            $table->dropColumn(['energy_source', 'energy_key', 'energy_unit', 'energy_version', 'energy_value', 'energy_at']);
        });
    }

    private function roles(bool $grant): void
    {
        foreach (DB::table('roles')->where('is_system', true)->where('is_owner', false)->get() as $role) {
            $held = json_decode($role->permissions ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            $add = match ($role->name) {
                'System administrator' => self::PERMISSIONS,
                'Read only', 'Auditor' => ['energy.view'],
                default => [],
            };
            $changed = $grant ? array_unique([...$held, ...$add]) : array_diff($held, self::PERMISSIONS);
            DB::table('roles')->where('id', $role->id)->update([
                'permissions' => json_encode(array_values($changed), JSON_THROW_ON_ERROR),
            ]);
        }
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The icons administrators choose for systems and OS templates (docs/adr/0114). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['operating_systems', 'os_templates'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->string('icon_source', 10)->nullable();
                $table->string('icon_value', 500)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['operating_systems', 'os_templates'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn(['icon_source', 'icon_value']);
            });
        }
    }
};

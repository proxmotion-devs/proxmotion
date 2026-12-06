<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Encrypted inputs grow to about twice their JSON size, past the 64 KiB of a
 * MariaDB/MySQL TEXT column with large inputs (the outputs are LONGTEXT already).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_installations', function (Blueprint $table) {
            $table->longText('inputs')->change();
        });

        Schema::table('app_runs', function (Blueprint $table) {
            $table->longText('inputs')->change();
        });
    }

    public function down(): void
    {
        Schema::table('app_installations', function (Blueprint $table) {
            $table->text('inputs')->change();
        });

        Schema::table('app_runs', function (Blueprint $table) {
            $table->text('inputs')->change();
        });
    }
};

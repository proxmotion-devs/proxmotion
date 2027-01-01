<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('extensions', function (Blueprint $table): void {
            $table->uuid('module_job')->nullable();
            $table->json('module_roles')->nullable();
            $table->boolean('module_billing')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('extensions', function (Blueprint $table): void {
            $table->dropColumn(['module_roles', 'module_billing', 'module_job']);
        });
    }
};

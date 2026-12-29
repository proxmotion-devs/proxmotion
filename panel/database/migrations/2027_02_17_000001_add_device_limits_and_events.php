<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('extension_devices', function (Blueprint $table): void {
            $table->json('limits')->nullable();
            $table->json('limit_problems')->nullable();
            $table->json('events')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('extension_devices', function (Blueprint $table): void {
            $table->dropColumn(['limits', 'limit_problems', 'events']);
        });
    }
};

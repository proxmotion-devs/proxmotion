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
            $table->boolean('read_requested')->default(false);
            $table->unsignedTinyInteger('failed_readings')->default(0);
            $table->string('alert_health', 16)->nullable();
            $table->json('pending_notices')->nullable();
            $table->json('translations')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('extension_devices', function (Blueprint $table): void {
            $table->dropColumn(['read_requested', 'failed_readings', 'alert_health', 'pending_notices', 'translations']);
        });
    }
};

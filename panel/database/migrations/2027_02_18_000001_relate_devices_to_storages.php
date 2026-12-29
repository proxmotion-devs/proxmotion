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
            $table->foreignId('responsible_id')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::create('extension_device_storages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('extension_device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('network_storage_id')->constrained()->cascadeOnDelete();
            $table->unique(['extension_device_id', 'network_storage_id'], 'extension_device_storage_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('extension_device_storages');
        Schema::table('extension_devices', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('responsible_id');
        });
    }
};

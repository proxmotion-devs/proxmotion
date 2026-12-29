<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('extensions', function (Blueprint $table): void {
            $table->timestamp('disabled_at')->nullable();
            // Set while only its devices' history is left.
            $table->timestamp('uninstalled_at')->nullable();
        });
        Schema::create('extension_devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('extension_id')->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('host', 253);
            $table->unsignedInteger('port');
            // Encrypted; erased when the extension is uninstalled.
            $table->text('username')->nullable();
            $table->text('password')->nullable();
            $table->string('public_key', 60)->nullable();
            $table->json('settings');
            $table->boolean('is_enabled')->default(true);
            $table->string('status', 16)->default('waiting');
            $table->string('error', 500)->nullable();
            // What the last good reading found; a failed one leaves it as it is.
            $table->string('health', 16)->default('unknown');
            $table->longText('device')->nullable();
            $table->longText('components')->nullable();
            $table->longText('metrics')->nullable();
            $table->longText('state')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('next_read_at')->nullable();
            // Held by the process that reads it now.
            $table->char('claim', 16)->nullable();
            $table->timestamp('claimed_until')->nullable();
            $table->timestamps();
            $table->index(['is_enabled', 'next_read_at']);
        });
        Schema::create('extension_readings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('extension_device_id')->constrained()->cascadeOnDelete();
            $table->string('resolution', 8);
            $table->timestamp('starts_at');
            // Raw: value by metric. Hour and day: [count, average, lowest, highest] by metric.
            $table->longText('figures');
            $table->unique(['extension_device_id', 'resolution', 'starts_at'], 'extension_readings_unique');
            $table->index(['resolution', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('extension_readings');
        Schema::dropIfExists('extension_devices');
        // Earlier versions know no extension without a package.
        DB::table('extensions')->whereNotNull('uninstalled_at')->delete();
        Schema::table('extensions', function (Blueprint $table): void {
            $table->dropColumn(['disabled_at', 'uninstalled_at']);
        });
    }
};

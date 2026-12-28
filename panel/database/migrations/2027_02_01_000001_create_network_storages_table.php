<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('network_storages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cluster_id')->constrained()->cascadeOnDelete();
            $table->string('name', 191);
            $table->string('type', 16);
            $table->string('server', 255)->nullable();
            $table->text('target')->nullable();
            $table->string('version', 16)->nullable();
            $table->json('content');
            $table->json('nodes');
            $table->boolean('disabled')->default(false);
            $table->boolean('is_present')->default(true);
            $table->timestamp('missing_since')->nullable();
            $table->timestamps();
            $table->unique(['cluster_id', 'name']);
        });

        Schema::table('storages', function (Blueprint $table): void {
            $table->timestamp('unavailable_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('storages', function (Blueprint $table): void {
            $table->dropColumn('unavailable_since');
        });
        Schema::dropIfExists('network_storages');
    }
};

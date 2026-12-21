<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The installation's own history (docs/adr/0068 §5, 0069 §3): its panel
 * backups and its upgrades. Panel backups leave both tables out and a restore
 * keeps them, so neither refers to other tables: the user who started a
 * backup is kept by id and name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('panel_backups', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('kind', 20);
            $table->string('status', 20)->index();
            $table->string('file')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->string('panel_version', 40);
            $table->json('summary')->nullable();
            $table->json('copies')->nullable();
            $table->json('error')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->boolean('verify_ok')->nullable();
            $table->json('verify_error')->nullable();
            $table->timestamp('restore_tested_at')->nullable();
            $table->boolean('restore_test_ok')->nullable();
            $table->json('restore_test_error')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->timestamps();
            $table->index(['kind', 'status', 'created_at']);
        });

        Schema::create('panel_upgrades', function (Blueprint $table) {
            $table->id();
            $table->string('from_version', 40)->nullable();
            $table->string('to_version', 40);
            $table->string('status', 20);
            $table->unsignedInteger('migrations')->default(0);
            $table->uuid('backup_uuid')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('panel_upgrades');
        Schema::dropIfExists('panel_backups');
    }
};

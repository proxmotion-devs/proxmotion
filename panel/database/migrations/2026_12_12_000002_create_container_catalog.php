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
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        Schema::create('container_archives', function (Blueprint $table) use ($mysql) {
            $table->id();
            $table->foreignId('storage_id')->constrained()->cascadeOnDelete();
            $volume = $table->string('volume');
            if ($mysql) {
                $volume->charset('utf8mb4')->collation('utf8mb4_bin');
            }
            $table->string('status', 16);
            $table->unique(['storage_id', 'volume']);
        });

        Schema::create('container_templates', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('name');
            $table->foreignId('operating_system_version_id')->constrained()->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('container_archive_container_template', function (Blueprint $table) {
            $table->foreignId('container_archive_id')->constrained(indexName: 'container_mapping_archive_fk')->cascadeOnDelete();
            $table->foreignId('container_template_id')->constrained(indexName: 'container_mapping_template_fk')->cascadeOnDelete();
            $table->primary(['container_archive_id', 'container_template_id'], 'container_template_archive_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('container_archive_container_template');
        Schema::dropIfExists('container_templates');
        Schema::dropIfExists('container_archives');
    }
};

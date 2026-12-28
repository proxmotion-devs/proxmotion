<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('san_luns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->string('wwid')->index();
            // Null while the node was never seen to reach the LUN.
            $table->string('devpath')->nullable();
            $table->string('transport')->nullable();
            $table->string('vendor')->nullable();
            $table->string('model')->nullable();
            $table->string('serial')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('alias')->nullable();
            $table->string('multipath', 16)->nullable();
            $table->string('usage', 16)->nullable();
            $table->boolean('in_use')->default(false);
            $table->string('detail')->nullable();
            $table->string('volume_group')->nullable();
            $table->string('storage')->nullable();
            $table->string('target')->nullable();
            $table->unsignedInteger('unit')->nullable();
            $table->unsignedSmallInteger('paths_active')->nullable();
            $table->unsignedSmallInteger('paths_expected')->nullable();
            $table->unsignedSmallInteger('paths_total')->nullable();
            $table->json('paths');
            $table->string('state', 16)->nullable();
            // The shared storage that needs this LUN on a node that does not see it.
            $table->string('expected_by')->nullable();
            $table->string('health', 16)->default('unknown');
            $table->json('health_problems')->nullable();
            $table->boolean('is_present')->default(true);
            $table->timestamp('missing_since')->nullable();
            $table->timestamps();
            $table->unique(['node_id', 'wwid']);
        });

        Schema::create('san_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->string('target');
            $table->string('portal');
            $table->string('state', 16);
            $table->string('storage')->nullable();
            $table->unsignedInteger('lun_count')->nullable();
            $table->timestamps();
            $table->unique(['node_id', 'target', 'portal']);
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->timestamp('san_read_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('san_read_at');
        });
        Schema::dropIfExists('san_sessions');
        Schema::dropIfExists('san_luns');
    }
};

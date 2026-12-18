<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_interruptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('cluster_id');
            $table->unsignedBigInteger('node_id');
            $table->unsignedInteger('vmid');
            $table->unsignedInteger('memory_mib');
            $table->timestamp('slot');
            $table->string('reason', 16);
            $table->boolean('recovered')->default(false);
            $table->unique(['server_id', 'slot']);
            $table->index(['cluster_id', 'recovered', 'slot']);
            $table->index('slot');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_interruptions');
    }
};

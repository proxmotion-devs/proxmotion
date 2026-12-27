<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What nodes, storages and IPv4 pools held each day, for forecasts (docs/adr/0094).
        Schema::create('capacity_samples', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('resource', 20);
            $table->unsignedBigInteger('subject_id');
            $table->double('used');
            $table->double('capacity');
            $table->timestamps();
            $table->unique(['resource', 'subject_id', 'day']);
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('capacity_samples');
    }
};

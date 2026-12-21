<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resource scopes (docs/adr/0067 §2): the locations, clusters and nodes an
 * administrator without unrestricted scope reaches, with exclusions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_scopes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('scope_type', 16);
            $table->unsignedBigInteger('scope_id');
            $table->string('effect', 8);
            $table->timestamps();
            $table->unique(['user_id', 'scope_type', 'scope_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_scopes');
    }
};

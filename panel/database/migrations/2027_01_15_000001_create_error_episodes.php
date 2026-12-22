<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('error_groups', function (Blueprint $table) {
            // How it is known that the error is over; null for errors that ended before this was recorded.
            $table->string('recovered_by', 20)->nullable();
        });

        // Earlier times an error was there: written when it comes back (docs/adr/0073 §2).
        Schema::create('error_episodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('error_group_id')->constrained()->cascadeOnDelete();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('ended_by', 20)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedBigInteger('occurrences');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_episodes');
        Schema::table('error_groups', function (Blueprint $table) {
            $table->dropColumn('recovered_by');
        });
    }
};

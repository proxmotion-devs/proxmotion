<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clusters', function (Blueprint $table) {
            $table->timestamp('usage_checked_at')->nullable();
        });
        Schema::table('usage_interruptions', function (Blueprint $table) {
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->boolean('coarse')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('usage_interruptions', fn (Blueprint $table) => $table->dropColumn(['ends_at', 'retry_at', 'coarse']));
        Schema::table('clusters', fn (Blueprint $table) => $table->dropColumn('usage_checked_at'));
    }
};

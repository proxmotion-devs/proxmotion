<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_rollups', function (Blueprint $table) {
            $table->json('metric_counts')->nullable()->after('samples');
        });
    }

    public function down(): void
    {
        Schema::table('usage_rollups', function (Blueprint $table) {
            $table->dropColumn('metric_counts');
        });
    }
};

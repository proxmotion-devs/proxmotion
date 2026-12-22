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
            // A lasting state counts as one occurrence: since when it is there and in how many checks it was seen.
            $table->timestamp('opened_at')->nullable();
            $table->unsignedBigInteger('observations')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('error_groups', function (Blueprint $table) {
            $table->dropColumn(['opened_at', 'observations']);
        });
    }
};

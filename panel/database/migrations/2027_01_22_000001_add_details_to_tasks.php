<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Names and values of the task's time (docs/adr/0092); null for earlier tasks.
        Schema::table('tasks', function (Blueprint $table) {
            $table->json('details')->nullable()->after('input');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('details');
        });
    }
};

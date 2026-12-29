<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notices', function (Blueprint $table) {
            // Notices of one outage share it (docs/adr/0112).
            $table->uuid('incident')->nullable()->index();
            // Some recipients were spared the message: they know of the outage behind it.
            $table->boolean('is_held')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('notices', function (Blueprint $table) {
            $table->dropIndex(['incident']);
            $table->dropColumn(['incident', 'is_held']);
        });
    }
};

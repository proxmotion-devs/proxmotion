<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a suspended server was suspended: shut down or paused (docs/adr/0058).
 * Empty while it is not suspended; servers suspended before were shut down.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('suspend_mode', 16)->nullable()->after('suspension_cause');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('suspend_mode');
        });
    }
};

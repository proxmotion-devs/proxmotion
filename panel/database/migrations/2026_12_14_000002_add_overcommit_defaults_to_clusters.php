<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Over-commit a cluster's new nodes start with (the nodes keep their own,
 * which administrators may set for all of them at once).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clusters', function (Blueprint $table) {
            $table->decimal('cpu_overcommit', 5, 2)->default(4);
            $table->decimal('memory_overcommit', 5, 2)->default(1);
            $table->decimal('disk_overcommit', 5, 2)->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('clusters', function (Blueprint $table) {
            $table->dropColumn(['cpu_overcommit', 'memory_overcommit', 'disk_overcommit']);
        });
    }
};

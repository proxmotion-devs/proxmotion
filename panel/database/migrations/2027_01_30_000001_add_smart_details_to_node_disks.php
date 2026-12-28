<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What SMART says of a disk beyond its result, and when it appeared or vanished (docs/adr/0101). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('node_disks', function (Blueprint $table) {
            $table->string('vendor')->nullable();
            // read, unsupported or failed; null until the next reading.
            $table->string('smart_state', 16)->nullable();
            $table->timestamp('smart_read_at')->nullable();
            $table->json('smart_details')->nullable();
            // Null for a disk of the node's first reading: nobody saw it arrive.
            $table->timestamp('appeared_at')->nullable();
            $table->timestamp('missing_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('node_disks', function (Blueprint $table) {
            $table->dropColumn(['vendor', 'smart_state', 'smart_read_at', 'smart_details', 'appeared_at', 'missing_since']);
        });
    }
};

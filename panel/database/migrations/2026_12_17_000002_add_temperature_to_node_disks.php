<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A physical disk's temperature from SMART, read with its health
     * (docs/adr/0059 §2); null when it could not be read.
     */
    public function up(): void
    {
        Schema::table('node_disks', function (Blueprint $table) {
            $table->unsignedSmallInteger('temperature_celsius')->nullable()->after('wearout');
        });
    }

    public function down(): void
    {
        Schema::table('node_disks', function (Blueprint $table) {
            $table->dropColumn('temperature_celsius');
        });
    }
};

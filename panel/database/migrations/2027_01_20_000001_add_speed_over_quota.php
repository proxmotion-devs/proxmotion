<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A lower port speed instead of a suspension once the traffic quota is used
 * up (docs/adr/0087): per package, and what applies to a server right now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedInteger('over_quota_speed_mbps')->nullable()->after('port_speed_mbps');
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedInteger('throttled_mbps')->nullable()->after('port_speed_mbps');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('throttled_mbps');
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('over_quota_speed_mbps');
        });
    }
};

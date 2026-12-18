<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedInteger('live_vmid')->nullable()
                ->virtualAs("case when status <> 'terminated' then vmid end");
        });

        // Keep the cluster foreign key indexed throughout the switch.
        Schema::table('servers', function (Blueprint $table) {
            $table->unique(['cluster_id', 'live_vmid']);
            $table->index(['cluster_id', 'vmid']);
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->dropUnique(['cluster_id', 'vmid']);
        });
    }

    public function down(): void
    {
        // Restore uniqueness first so rollback stops safely if a VMID was reused.
        Schema::table('servers', function (Blueprint $table) {
            $table->unique(['cluster_id', 'vmid']);
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->dropUnique(['cluster_id', 'live_vmid']);
            $table->dropIndex(['cluster_id', 'vmid']);
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('live_vmid');
        });
    }
};

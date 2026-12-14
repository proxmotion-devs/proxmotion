<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A move whose task failed while Proxmox may still be copying its VM: it
     * holds its target VMID and addresses until StopMoveMigration knows
     * whether the copy finished (App\Models\ServerMove::settled()).
     */
    public function up(): void
    {
        Schema::table('server_moves', function (Blueprint $table) {
            $table->timestamp('settling_at')->nullable()->after('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::table('server_moves', function (Blueprint $table) {
            $table->dropColumn('settling_at');
        });
    }
};

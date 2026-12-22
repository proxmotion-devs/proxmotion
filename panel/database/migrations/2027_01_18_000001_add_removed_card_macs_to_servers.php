<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * MAC addresses of network cards the panel removed, so that one a rollback
     * or restore brings back is not taken for a card made by hand (docs/adr/0076).
     */
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->json('removed_card_macs')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('removed_card_macs');
        });
    }
};

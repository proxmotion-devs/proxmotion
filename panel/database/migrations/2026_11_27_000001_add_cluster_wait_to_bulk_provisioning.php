<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provisioning_batch_items', function (Blueprint $table): void {
            $table->boolean('waiting_for_cluster')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('provisioning_batch_items', function (Blueprint $table): void {
            $table->dropColumn('waiting_for_cluster');
        });
    }
};

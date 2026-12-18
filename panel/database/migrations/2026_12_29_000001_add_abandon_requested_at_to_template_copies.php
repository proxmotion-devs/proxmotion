<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('template_copies', function (Blueprint $table): void {
            $table->timestamp('abandon_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('template_copies', function (Blueprint $table): void {
            $table->dropColumn('abandon_requested_at');
        });
    }
};

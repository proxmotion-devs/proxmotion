<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an adopted server cannot know from the panel's own work: whether its
 * VM runs Windows when no OS template was chosen, and that its password was
 * typed in by an administrator and never checked (docs/adr/0088).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('adopted_platform', 16)->nullable()->after('os_template_id');
            $table->boolean('root_password_unverified')->default(false)->after('root_password_unrevealed');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['adopted_platform', 'root_password_unverified']);
        });
    }
};

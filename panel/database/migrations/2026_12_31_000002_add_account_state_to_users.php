<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account state for user management (docs/adr/0067 §3): disabled users,
 * who created whom, the last sign-in, and the session epoch that ends every
 * session of a user at once (§2.9).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('disabled_at')->nullable()->after('access_version');
            $table->foreignId('created_by_id')->nullable()->after('disabled_at')->constrained('users')->nullOnDelete();
            $table->timestamp('last_login_at')->nullable()->after('created_by_id');
            $table->string('last_login_ip', 45)->nullable()->after('last_login_at');
            $table->unsignedInteger('session_epoch')->default(0)->after('last_login_ip');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by_id');
            $table->dropColumn(['disabled_at', 'last_login_at', 'last_login_ip', 'session_epoch']);
        });
    }
};

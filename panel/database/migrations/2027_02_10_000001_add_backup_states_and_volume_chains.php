<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the storages say of the panel's backups, and which storages chain volumes for snapshots (docs/adr/0107). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storages', function (Blueprint $table) {
            $table->boolean('volume_chains')->default(false);
            $table->string('datastore')->nullable();
        });
        Schema::table('backups', function (Blueprint $table) {
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('missing_since')->nullable();
            $table->boolean('verified')->nullable();
            $table->boolean('is_encrypted')->default(false);
            $table->boolean('is_protected')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('backups', fn (Blueprint $table) => $table->dropColumn(['checked_at', 'missing_since', 'verified', 'is_encrypted', 'is_protected']));
        Schema::table('storages', fn (Blueprint $table) => $table->dropColumn(['volume_chains', 'datastore']));
    }
};

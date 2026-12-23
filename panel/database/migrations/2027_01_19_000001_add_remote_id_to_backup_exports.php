<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The ID of a copy where files are not found by their name (Google Drive, docs/adr/0083). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_exports', function (Blueprint $table): void {
            $table->string('remote_id', 200)->nullable()->after('sha256');
        });
    }

    public function down(): void
    {
        Schema::table('backup_exports', function (Blueprint $table): void {
            $table->dropColumn('remote_id');
        });
    }
};
